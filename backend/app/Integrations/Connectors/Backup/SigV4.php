<?php

namespace App\Integrations\Connectors\Backup;

/** AWS Signature Version 4 for S3 (header signing). Pure functions so the algorithm is unit-testable against AWS's published example. */
final class SigV4
{
    /**
     * @param  array<string,string>  $query
     * @return array<string,string> request headers (Authorization, x-amz-date, x-amz-content-sha256; Host is set by the HTTP client from the URL)
     */
    public static function sign(string $method, string $host, string $path, array $query, string $payloadSha256, string $region, string $accessKey, string $secretKey, ?int $time = null, string $service = 's3'): array
    {
        $time ??= time();
        $amzDate = gmdate('Ymd\THis\Z', $time);
        $date = gmdate('Ymd', $time);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadSha256, 'x-amz-date' => $amzDate];
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k.':'.trim($v)."\n";
        }
        $signed = implode(';', array_keys($headers));
        $canonical = implode("\n", [strtoupper($method), $path, self::canonicalQuery($query), $canonicalHeaders, $signed, $payloadSha256]);
        $scope = "$date/$region/$service/aws4_request";
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service, hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4'.$secretKey, true), true), true), true);
        $signature = hash_hmac('sha256', $toSign, $k);

        return [
            'x-amz-date' => $amzDate,
            'x-amz-content-sha256' => $payloadSha256,
            'Authorization' => "AWS4-HMAC-SHA256 Credential=$accessKey/$scope, SignedHeaders=$signed, Signature=$signature",
        ];
    }

    /** @param array<string,string> $query */
    public static function canonicalQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[rawurlencode((string) $k)] = rawurlencode((string) $v);
        }
        ksort($pairs);

        return implode('&', array_map(static fn ($k, $v) => "$k=$v", array_keys($pairs), $pairs));
    }
}
