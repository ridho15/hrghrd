<?php

namespace App\Support;

/**
 * Tanda tangan HMAC untuk panggilan HRIS -> server Time Tracking.
 * Yang ditandatangani: timestamp, method, path+query, dan sha256 body, supaya
 * permintaan yang tertangkap tidak bisa diputar ulang ke endpoint lain.
 */
final class HrgSignature
{
    /** @return array{X-HRG-Timestamp: string, X-HRG-Signature: string} */
    public static function headers(string $secret, string $method, string $pathQuery, string $body = ''): array
    {
        $timestamp = (string) now()->timestamp;
        $canonical = $timestamp."\n".strtoupper($method)."\n".$pathQuery."\n".hash('sha256', $body);

        return ['X-HRG-Timestamp' => $timestamp, 'X-HRG-Signature' => hash_hmac('sha256', $canonical, $secret)];
    }
}
