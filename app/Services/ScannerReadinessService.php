<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class ScannerReadinessService
{
    public const ALLOWED_COMMANDS = [
        'resource' => '/system resource print',
        'interfaces' => '/interface print terse',
        'bridges' => '/interface bridge print terse',
        'bridge_ports' => '/interface bridge port print terse',
        'bridge_hosts' => '/interface bridge host print terse',
        'ip_addresses' => '/ip address print terse',
        'arp' => '/ip arp print terse',
        'dhcp_leases' => '/ip dhcp-server lease print terse',
        'identity' => '/system identity print',
    ];

    private const APPROVED_OPTIONAL_READ_ONLY_COMMANDS = [
        '/ip hotspot active print terse without-paging proplist=mac-address,address,server,login-by',
        '/ip hotspot host print terse without-paging proplist=mac-address,address,to-address,server,bridge-port',
        '/ip hotspot ip-binding print terse without-paging proplist=mac-address,address,to-address,server,type,disabled',
        '/ppp active print terse without-paging proplist=caller-id,address,service',
        '/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running',
    ];

    public function scannerMode(): string
    {
        return config('services.mikrotik.scanner_mode', 'mock');
    }

    public function pythonBinary(): string
    {
        return config('services.mikrotik.python_binary', 'python');
    }

    public function scriptPath(): string
    {
        return base_path('scanner/mikrotik_scanner.py');
    }

    public function scriptExists(): bool
    {
        return is_file($this->scriptPath());
    }

    public function configuredCommands(): array
    {
        return $this->extractCommandMap('READ_ONLY_COMMANDS');
    }

    public function configuredOptionalCommands(): array
    {
        return $this->extractCommandMap('OPTIONAL_READ_ONLY_COMMANDS');
    }

    public function commandListMatchesAllowed(): bool
    {
        return $this->configuredCommands() === self::ALLOWED_COMMANDS
            && $this->commandSafetyFindings($this->configuredOptionalCommands()) === [];
    }

    public function forbiddenCommandFindings(): array
    {
        return $this->commandSafetyFindings(array_merge(
            $this->configuredCommands(),
            $this->configuredOptionalCommands()
        ));
    }

    public function commandSafetyFindings(array $commands): array
    {
        $findings = [];

        foreach ($commands as $key => $command) {
            if (! is_string($command)) {
                $findings[] = $key . ': command must be a string';
                continue;
            }

            $approvedCommands = array_merge(
                array_values(self::ALLOWED_COMMANDS),
                self::APPROVED_OPTIONAL_READ_ONLY_COMMANDS
            );

            if (! in_array($command, $approvedCommands, true)) {
                $findings[] = $key . ': command does not exactly match an approved read-only command';
            }
        }

        return array_values(array_unique($findings));
    }

    public function pythonCheck(): array
    {
        return $this->runPythonCommand([$this->pythonBinary(), '--version']);
    }

    public function paramikoCheck(): array
    {
        return $this->runPythonCommand([$this->pythonBinary(), '-c', 'import paramiko; print("ok")']);
    }

    public function checks(): array
    {
        $python = $this->pythonCheck();
        $paramiko = $python['ok'] ? $this->paramikoCheck() : [
            'ok' => false,
            'message' => 'Skipped because Python did not execute successfully.',
        ];

        return [
            'scanner_mode' => $this->scannerMode(),
            'python_binary' => $this->pythonBinary(),
            'script_path' => $this->scriptPath(),
            'script_exists' => $this->scriptExists(),
            'python' => $python,
            'paramiko' => $paramiko,
            'commands' => $this->configuredCommands(),
            'optional_commands' => $this->configuredOptionalCommands(),
            'allowed_commands' => self::ALLOWED_COMMANDS,
            'command_list_matches_allowed' => $this->commandListMatchesAllowed(),
            'forbidden_findings' => $this->forbiddenCommandFindings(),
        ];
    }

    private function runPythonCommand(array $command): array
    {
        try {
            $process = new Process($command);
            $process->setTimeout(8);
            $process->run();

            return [
                'ok' => $process->isSuccessful(),
                'message' => trim($process->getOutput() ?: $process->getErrorOutput()) ?: 'No output.',
            ];
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'message' => 'Unable to run configured Python binary.',
            ];
        }
    }

    private function extractCommandMap(string $constant): array
    {
        if (! $this->scriptExists()) {
            return [];
        }

        $source = (string) file_get_contents($this->scriptPath());
        $pattern = '/' . preg_quote($constant, '/') . '\s*=\s*\{(?P<body>.*?)\n\}/s';

        if (! preg_match($pattern, $source, $match)) {
            return [];
        }

        preg_match_all('/"([^"]+)"\s*:\s*"([^"]+)"/', $match['body'], $commands, PREG_SET_ORDER);

        return collect($commands)
            ->mapWithKeys(fn (array $command) => [$command[1] => $command[2]])
            ->all();
    }
}
