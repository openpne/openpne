<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Outbound\FetchedResponse;
use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use Illuminate\Support\Str;

/** The three requests that go to a destination. All leave through the outbound guard, and none follows a redirect. */
class CallSender
{
    /** Read of the answer: enough for the echo of a challenge. */
    private const MAX_ANSWER_BYTES = 4096;

    /** For the whole request. A receiver is to answer first and work afterwards. */
    private const SECONDS = 5;

    private const CLAUDE_TASK = '#\Ahttps://api\.anthropic\.com/v1/claude_code/routines/trig_[A-Za-z0-9_-]+/fire\z#';

    public function __construct(private readonly SafeHttpFetcher $fetcher) {}

    public static function isClaudeTask(string $url): bool
    {
        return preg_match(self::CLAUDE_TASK, $url) === 1;
    }

    /** The address says it: that host takes no webhook. */
    public static function kindOf(string $url): DestinationKind
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) === 'api.anthropic.com' ? DestinationKind::ClaudeTask : DestinationKind::Webhook;
    }

    /** In the form of Standard Webhooks, as MCP Events asks for. */
    public static function newSecret(): string
    {
        return 'whsec_'.base64_encode(random_bytes(32));
    }

    public static function isSecret(string $secret): bool
    {
        $key = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : false;

        return $key !== false && strlen($key) >= 24 && strlen($key) <= 64;
    }

    /** @throws OutboundException */
    public function send(AiCallDestination $destination, AiCall $call): FetchedResponse
    {
        if ($destination->kind === DestinationKind::ClaudeTask) {
            return $this->post($destination->url, ['text' => CallEvent::howToAnswer($call)], [
                'Authorization' => 'Bearer '.$destination->secret,
                'anthropic-version' => '2023-06-01',
            ]);
        }

        return $this->signed($destination->url, $destination->secret, CallEvent::id($call), CallEvent::occurrence($call), $destination);
    }

    /**
     * Whether whoever answers at $url holds the secret and wants the calls: without this, anybody with an AI account could
     * have the site post to a server that never asked for it.
     *
     * @throws OutboundException
     */
    public function confirms(string $url, #[\SensitiveParameter] string $secret): bool
    {
        $challenge = Str::random(40);
        $answer = $this->signed($url, $secret, 'verification-'.Str::random(16), ['type' => 'verification', 'challenge' => $challenge]);
        $echo = json_decode($answer->body, true);

        return $answer->status >= 200 && $answer->status < 300
            && is_array($echo) && is_string($echo['challenge'] ?? null) && hash_equals($challenge, $echo['challenge']);
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws OutboundException
     */
    private function signed(string $url, #[\SensitiveParameter] string $secret, string $id, array $payload, ?AiCallDestination $destination = null): FetchedResponse
    {
        $at = (string) now()->getTimestamp();
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = base64_encode(hash_hmac('sha256', "{$id}.{$at}.{$body}", (string) base64_decode(substr($secret, 6)), true));

        return $this->post($url, $body, [
            'webhook-id' => $id,
            'webhook-timestamp' => $at,
            'webhook-signature' => 'v1,'.$signature,
            ...($destination?->kind === DestinationKind::Subscription ? ['X-MCP-Subscription-Id' => 'sub_'.$destination->getKey()] : []),
        ]);
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  array<string, string>  $headers
     *
     * @throws OutboundException
     */
    private function post(string $url, array|string $body, array $headers): FetchedResponse
    {
        return $this->fetcher->post(
            $url,
            is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ['Content-Type' => 'application/json', ...$headers],
            self::MAX_ANSWER_BYTES,
            microtime(true) + self::SECONDS,
        );
    }
}
