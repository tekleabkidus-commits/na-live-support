<?php

declare(strict_types=1);

namespace App\Domain\Audit\Chain;

/**
 * Signs a verification report (Doc 17 FR-13), so that somebody who gets the file can tell that it
 * came from this system and was not changed.
 *
 * Ed25519. The private key is derived from APP_KEY and exists only in memory; the public key is in
 * every report and is printed by `audit:verify --public-key`, so an auditor can note it down once
 * and compare it later. A new APP_KEY means a new public key: say so to whoever holds the old one.
 */
final class ReportSigner
{
    /**
     * @param  array<string, mixed>  $report
     * @return array{report: array<string, mixed>, signature: array{algorithm: string, public_key: string, value: string}}
     */
    public static function sign(array $report): array
    {
        $pair = self::pair();

        return ['report' => $report, 'signature' => [
            'algorithm' => 'ed25519', 'public_key' => self::publicKey(),
            'value' => base64_encode(sodium_crypto_sign_detached(self::bytes($report), sodium_crypto_sign_secretkey($pair))),
        ]];
    }

    /** @param array{report: array<string, mixed>, signature: array{algorithm: string, public_key: string, value: string}} $signed */
    public static function isValid(array $signed): bool
    {
        $signature = base64_decode($signed['signature']['value'], true);
        $key = base64_decode($signed['signature']['public_key'], true);

        return is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($signature, self::bytes($signed['report']), $key);
    }

    public static function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(self::pair()));
    }

    /** @param array<string, mixed> $report */
    private static function bytes(array $report): string
    {
        return json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return non-empty-string */
    private static function pair(): string
    {
        return sodium_crypto_sign_seed_keypair(hash_hkdf('sha256', config()->string('app.key'), SODIUM_CRYPTO_SIGN_SEEDBYTES, 'audit-report-signing-v1'));
    }
}
