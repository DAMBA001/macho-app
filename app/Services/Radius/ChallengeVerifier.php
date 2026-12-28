<?php

namespace App\Services\Radius;

/**
 * Checks CHAP (RFC 1994) and MS-CHAPv2 (RFC 2759) responses against a
 * stored password, so the password never leaves the application.
 */
final class ChallengeVerifier
{
    public function chap(string $password, string $response, string $challenge): bool
    {
        if (strlen($response) !== 17 || $challenge === '') {
            return false;
        }

        $expected = md5($response[0].$password.$challenge, true);

        return hash_equals($expected, substr($response, 1));
    }

    /**
     * @return array<string, string>|null The reply attributes on success.
     */
    public function msChapV2(string $username, string $password, string $response, string $challenge): ?array
    {
        if (strlen($response) !== 50 || strlen($challenge) !== 16) {
            return null;
        }

        $ident = $response[0];
        $peer = substr($response, 2, 16);
        $given = substr($response, 26, 24);

        $slash = strrpos($username, '\\');
        $user = $slash === false ? $username : substr($username, $slash + 1);

        $hash = substr(sha1($peer.$challenge.$user, true), 0, 8);
        $ntHash = hash('md4', mb_convert_encoding($password, 'UTF-16LE', 'UTF-8'), true);
        $padded = $ntHash.str_repeat("\0", 5);
        $expected = '';

        foreach ([0, 7, 14] as $offset) {
            $expected .= $this->des(substr($padded, $offset, 7), $hash);
        }

        if (! hash_equals($expected, $given)) {
            return null;
        }

        $hashHash = hash('md4', $ntHash, true);
        $digest = sha1($hashHash.$given.'Magic server to client signing constant', true);
        $success = 'S='.strtoupper(sha1($digest.$hash.'Pad to make it do more than one iteration'));

        $master = substr(sha1($hashHash.$given.'This is the MPPE Master Key', true), 0, 16);

        return [
            'MS-CHAP2-Success' => '0x'.bin2hex($ident.$success),
            'MS-MPPE-Recv-Key' => '0x'.bin2hex($this->mppe($master, 'On the client side, this is the send key; on the server side, it is the receive key.')),
            'MS-MPPE-Send-Key' => '0x'.bin2hex($this->mppe($master, 'On the client side, this is the receive key; on the server side, it is the send key.')),
        ];
    }

    private function mppe(string $master, string $magic): string
    {
        return substr(sha1($master.str_repeat("\0", 40).$magic.str_repeat("\xf2", 40), true), 0, 16);
    }

    private function des(string $seven, string $block): string
    {
        $b = array_values(unpack('C*', $seven));
        $key = [
            $b[0] & 0xFE,
            (($b[0] << 7) | ($b[1] >> 1)) & 0xFE,
            (($b[1] << 6) | ($b[2] >> 2)) & 0xFE,
            (($b[2] << 5) | ($b[3] >> 3)) & 0xFE,
            (($b[3] << 4) | ($b[4] >> 4)) & 0xFE,
            (($b[4] << 3) | ($b[5] >> 5)) & 0xFE,
            (($b[5] << 2) | ($b[6] >> 6)) & 0xFE,
            ($b[6] << 1) & 0xFE,
        ];
        $key = pack('C*', ...$key);

        // Two-key triple DES with one repeated key is single DES, which OpenSSL 3 no longer offers.
        return openssl_encrypt($block, 'des-ede-ecb', $key.$key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
    }
}
