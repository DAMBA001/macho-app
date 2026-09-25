<?php

namespace App\Services;

use App\Models\MikrotikDevice;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class MikrotikScannerService
{
    public function __construct(private MikrotikScanParserService $parser)
    {
    }

    public function testConnection(MikrotikDevice $device): array
    {
        return $this->runReadOnlyScanner($device, 'probe');
    }

    public function scanForAps(MikrotikDevice $device): array
    {
        $scannerResult = $this->runReadOnlyScanner($device, 'full');

        return $this->parser->parse($scannerResult);
    }

    private function runReadOnlyScanner(MikrotikDevice $device, string $mode): array
    {
        $password = $device->getDecryptedPassword() ?? '';
        $python = config('services.mikrotik.python_binary', 'python');
        $scriptPath = base_path('scanner/mikrotik_scanner.py');

        if (! filled($python)) {
            return $this->diagnosticFailure(
                'python_binary_invalid',
                'Python binary invalid.',
                'Set PYTHON_BINARY to a working Python executable.'
            );
        }

        if (! is_file($scriptPath)) {
            return $this->diagnosticFailure(
                'scanner_script_missing',
                'Scanner script missing.',
                'Confirm scanner/mikrotik_scanner.py exists on the server.'
            );
        }

        $command = [
            $python,
            $scriptPath,
            '--host',
            $device->host,
            '--port',
            (string) $device->ssh_port,
            '--username',
            $device->username,
            '--password-stdin',
            '--mode',
            $mode,
        ];

        $process = new Process($command, base_path(), $this->scannerEnvironment());

        $process->setInput($password);
        $process->setTimeout(60);

        try {
            $process->run();
        } catch (ProcessTimedOutException $exception) {
            return $this->diagnosticFailure(
                'scanner_process_timeout',
                'MikroTik scanner process timed out.',
                'The scanner exceeded its 60-second process limit. Optional sources use shorter independent limits.',
                'laravel_process'
            );
        } catch (\Throwable $exception) {
            return $this->diagnosticFailure(
                'python_binary_invalid',
                'Python binary invalid.',
                'The configured Python binary could not be started.',
                'laravel_process'
            );
        }

        $output = trim($process->getOutput());
        $errorOutput = trim($process->getErrorOutput());
        $processMeta = $this->processMeta($process, $output, $errorOutput);

        if (! $process->isSuccessful() && $output === '') {
            $failure = array_merge(
                $this->diagnosticFromError($errorOutput ?: 'Python scanner failed without output.', 'laravel_process'),
                $processMeta
            );

            $this->logProcessFailure($device, $mode, $command, $processMeta, $errorOutput, 'laravel_process');

            return $failure;
        }

        $decoded = json_decode($output, true);

        if (! is_array($decoded)) {
            $failure = array_merge($this->diagnosticFailure(
                'invalid_json',
                'Invalid scanner JSON output.',
                'The scanner process ran, but Laravel could not parse its JSON response.',
                'json_decode'
            ), $processMeta);

            $this->logProcessFailure($device, $mode, $command, $processMeta, $errorOutput, 'json_decode');

            return $failure;
        }

        if (! ($decoded['success'] ?? false)) {
            $failure = array_merge($decoded, $this->diagnosticFromError(
                (string) ($decoded['error'] ?? 'Real MikroTik scanner failed.'),
                (string) ($decoded['stage'] ?? 'scanner')
            ), $processMeta);

            if (! ($process->isSuccessful())) {
                $this->logProcessFailure($device, $mode, $command, $processMeta, $errorOutput, (string) ($decoded['stage'] ?? 'scanner'));
            }

            return $failure;
        }

        return array_merge($decoded, [
            'error_code' => null,
            'safe_message' => null,
            'technical_hint' => null,
        ], $processMeta);
    }

    private function diagnosticFromError(string $error, string $stage): array
    {
        $safeError = $this->redactSensitiveText($error);
        $lower = strtolower($safeError);

        if ($safeError === '') {
            return $this->diagnosticFailure(
                'scanner_no_output',
                'Scanner failed without output.',
                'Check Python, Paramiko, and server permissions.',
                $stage
            );
        }

        if (
            $stage === 'laravel_process'
            && (
                str_contains($lower, 'not recognized')
                || str_contains($lower, 'no such file')
                || str_contains($lower, 'cannot find')
                || str_contains($lower, 'not found')
                || str_contains($lower, 'unable to launch')
            )
        ) {
            return $this->diagnosticFailure(
                'python_binary_invalid',
                'Python binary invalid.',
                'The configured Python binary could not be started.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'paramiko is not installed') || str_contains($lower, 'no module named') && str_contains($lower, 'paramiko')) {
            return $this->diagnosticFailure(
                'paramiko_missing',
                'Paramiko missing.',
                'Install Paramiko for the configured Python: python -m pip install paramiko.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'authentication failed')) {
            return $this->diagnosticFailure(
                'ssh_auth_failed',
                'SSH authentication failed.',
                'Check the MikroTik username/password and confirm the user can log in with read-only permissions.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'connection reset') || str_contains($lower, 'connection closed') || str_contains($lower, 'error reading ssh protocol banner')) {
            return $this->diagnosticFailure(
                'ssh_connection_failed',
                'SSH connection failed.',
                'The host was reachable, but SSH did not complete. Check SSH service, RouterOS SSH compatibility, and network stability.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout')) {
            return $this->diagnosticFailure(
                'ssh_timeout',
                'SSH timeout.',
                'Check host reachability, SSH port, VPN/routing, and Windows firewall rules.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'connection refused')) {
            return $this->diagnosticFailure(
                'cannot_reach_host',
                'Cannot reach host.',
                'The host responded but refused SSH. Check SSH service and port.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'kex') || str_contains($lower, 'key exchange') || str_contains($lower, 'negotiation')) {
            return $this->diagnosticFailure(
                'ssh_negotiation_failed',
                'SSH negotiation failed.',
                'RouterOS and Paramiko could not agree on SSH algorithms. Check RouterOS version and Paramiko version.',
                $stage,
                $safeError
            );
        }

        if (str_contains($lower, 'password')) {
            return $this->diagnosticFailure(
                'ssh_auth_or_connection_failed',
                'MikroTik scanner authentication or connection failed.',
                'Check read-only credentials and network reachability.',
                $stage
            );
        }

        return $this->diagnosticFailure(
            'scanner_failed',
            'MikroTik scanner failed.',
            $safeError,
            $stage,
            $safeError
        );
    }

    private function diagnosticFailure(
        string $errorCode,
        string $safeMessage,
        string $technicalHint,
        string $stage = 'scanner',
        ?string $rawOutput = null
    ): array {
        return [
            'success' => false,
            'error' => $safeMessage,
            'error_code' => $errorCode,
            'safe_message' => $safeMessage,
            'technical_hint' => $this->redactSensitiveText($technicalHint),
            'raw_output' => $rawOutput ? $this->redactSensitiveText($rawOutput) : null,
            'stage' => $stage,
        ];
    }

    private function processMeta(Process $process, string $output, string $errorOutput): array
    {
        return [
            'process_exit_code' => $process->getExitCode(),
            'stdout_length' => strlen($output),
            'stderr_length' => strlen($errorOutput),
            'safe_stderr_excerpt' => $this->safeExcerpt($errorOutput),
            'working_directory' => base_path(),
        ];
    }

    private function logProcessFailure(
        MikrotikDevice $device,
        string $mode,
        array $command,
        array $processMeta,
        string $errorOutput,
        string $stage
    ): void {
        Log::warning('MikroTik scanner process failed.', [
            'gateway_id' => $device->id,
            'site_id' => $device->site_id,
            'account_id' => $device->account_id,
            'host' => $device->host,
            'port' => $device->ssh_port,
            'username' => $device->username,
            'mode' => $mode,
            'stage' => $stage,
            'command' => $this->safeCommand($command),
            'password_stdin_enabled' => in_array('--password-stdin', $command, true),
            'python_binary' => $command[0] ?? null,
            'scanner_script_path' => $command[1] ?? null,
            'working_directory' => base_path(),
            'env_keys' => $this->environmentKeys(),
            'scanner_env' => $this->safeScannerEnvironmentForLog(),
            'process_exit_code' => $processMeta['process_exit_code'] ?? null,
            'stdout_length' => $processMeta['stdout_length'] ?? null,
            'stderr_length' => $processMeta['stderr_length'] ?? null,
            'safe_stderr_excerpt' => $this->safeExcerpt($errorOutput),
        ]);
    }

    private function safeCommand(array $command): array
    {
        return $command;
    }

    private function environmentKeys(): array
    {
        $keys = array_unique(array_merge(array_keys($_ENV), array_keys($_SERVER)));
        sort($keys);

        return array_values(array_filter($keys, fn (string $key) => ! str_contains(strtolower($key), 'password')));
    }

    private function scannerEnvironment(): array
    {
        $systemRoot = $this->firstFilledEnv(['SystemRoot', 'SYSTEMROOT', 'windir', 'WINDIR']) ?: 'C:\\Windows';
        $userProfile = $this->firstFilledEnv(['USERPROFILE']);
        $temp = $this->firstFilledEnv(['TEMP', 'TMP']);

        return array_filter([
            'SystemRoot' => $systemRoot,
            'SYSTEMROOT' => $systemRoot,
            'WINDIR' => $systemRoot,
            'windir' => $systemRoot,
            'PATH' => $this->firstFilledEnv(['PATH', 'Path']),
            'Path' => $this->firstFilledEnv(['Path', 'PATH']),
            'USERPROFILE' => $userProfile,
            'TEMP' => $temp,
            'TMP' => $temp,
        ], fn (?string $value) => filled($value));
    }

    private function safeScannerEnvironmentForLog(): array
    {
        return collect($this->scannerEnvironment())
            ->map(fn (string $value) => Str::limit($value, 180))
            ->all();
    }

    private function firstFilledEnv(array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = getenv($key);

            if (filled($value)) {
                return (string) $value;
            }

            if (filled($_SERVER[$key] ?? null)) {
                return (string) $_SERVER[$key];
            }

            if (filled($_ENV[$key] ?? null)) {
                return (string) $_ENV[$key];
            }
        }

        return null;
    }

    private function safeExcerpt(string $text): ?string
    {
        $text = $this->redactSensitiveText($text);

        if ($text === '') {
            return null;
        }

        return Str::limit(preg_replace('/\s+/', ' ', $text) ?? $text, 2400);
    }

    private function redactSensitiveText(string $text): string
    {
        $text = preg_replace(
            '/\b(password|passwd|secret|token|credential|api[-_]?key|private[-_]?key)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|\S+)/i',
            '$1$2[redacted]',
            $text
        ) ?? $text;
        $text = preg_replace('/--password(?:-stdin)?\s+\S+/i', '--password [redacted]', $text) ?? $text;

        return trim($text);
    }
}
