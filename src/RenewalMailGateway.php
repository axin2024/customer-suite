<?php

declare(strict_types=1);

namespace CustomerSuite;

final class RenewalMailGateway
{
    public function __construct(private readonly ?string $url = null, private readonly ?string $secret = null)
    {
    }

    public function request(string $action, array $payload): array
    {
        $key = $payload['idempotency_key'];
        $url = $this->url ?? (getenv('CRM_RENEWAL_MAIL_URL') ?: '');
        $secret = $this->secret ?? (getenv('CRM_RENEWAL_MAIL_SECRET') ?: '');
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['fragment']) || strlen($secret) < 32) {
            return ['state' => 'unconfigured'];
        }
        $body = Input::json(['action' => $action] + $payload);
        $timestamp = time();
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => ['Content-Type: application/json', 'Accept: application/json', 'Idempotency-Key: ' . $key,
                    'X-CRM-Timestamp: ' . $timestamp, 'X-CRM-Signature: sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret)],
                'content' => $body, 'timeout' => 4, 'follow_location' => 0, 'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            return ['state' => 'unknown'];
        }
        try {
            $status = stream_get_meta_data($stream)['wrapper_data'][0] ?? '';
            $reply = stream_get_contents($stream, 4097);
            if (!preg_match('/^HTTP\/[\d.]+ 2[0-9]{2}\b/', $status) || $reply === false || strlen($reply) > 4096
                || stream_get_meta_data($stream)['timed_out']) {
                return ['state' => 'unknown'];
            }
            $data = json_decode($reply, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($data) || ($data['idempotency_key'] ?? null) !== $key) {
                return ['state' => 'unknown'];
            }
            return match ($data['state'] ?? null) {
                'accepted' => ['state' => 'accepted', 'reference' => Input::key($data['reference'] ?? null, '渠道回执编号', 160)],
                'not_accepted' => ['state' => 'not_accepted'],
                default => ['state' => 'unknown'],
            };
        } catch (\JsonException|BusinessError) {
            return ['state' => 'unknown'];
        } finally {
            fclose($stream);
        }
    }

    public static function authenticateReply(mixed $timestamp, mixed $signature, string $body, int $now): array
    {
        $secret = getenv('CRM_RENEWAL_REPLY_SECRET') ?: '';
        if (strlen($secret) < 32 || !is_string($timestamp) || !preg_match('/^[0-9]{10}$/D', $timestamp)
            || abs($now - (int) $timestamp) > 300 || !is_string($signature)
            || !hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature)) {
            throw new BusinessError('邮件渠道签名无效。', 401);
        }
        $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['type'] ?? null) !== 'message.replied') {
            throw new BusinessError('邮件回复事件格式无效。');
        }
        return $data;
    }
}
