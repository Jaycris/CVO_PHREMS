<?php

namespace App\Services\Crm;

use RuntimeException;

/**
 * The CRM could not answer.
 *
 * Carries a sentence fit to show an agent, because a commission page that dies
 * with a stack trace tells them nothing and a page that silently shows zero
 * tells them something false.
 */
class CrmUnavailable extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self('The CRM connection has not been set up yet. Ask IT to fill in CRM_API_BASE_URL and CRM_HRIS_API_TOKEN.');
    }

    /** No employee id to ask about — only possible on a half-made record. */
    public static function notLinked(): self
    {
        return new self('This employee has no HRIS Employee ID, so the CRM cannot be asked about them.');
    }

    /**
     * The CRM answered about a different employee than the one asked about.
     *
     * Nothing is shown. A mismatch here means the link and the CRM disagree,
     * and the wrong answer is not "probably fine" — it is one agent's earnings
     * on another agent's screen.
     */
    public static function wrongEmployee(string $claimed, string $expected): self
    {
        return new self(
            "The CRM returned commission data for employee {$claimed}, not {$expected}. "
            . 'Nothing is shown until that is sorted out. Ask HR to re-check the CRM link for this employee.'
        );
    }

    public static function unreachable(string $detail): self
    {
        return new self('Could not reach the CRM. ' . $detail);
    }

    /**
     * The CRM said no.
     *
     * Its own words are repeated when it supplied any. A bare "HTTP 422" sends
     * whoever reads it to the server log to find out which field the CRM
     * objected to, and the one person who can act on it — whoever maintains
     * the agent's record in the CRM — has no log to read.
     */
    public static function rejected(int $status, ?string $body = null): self
    {
        $reason = static::reasonFrom($body);

        return match (true) {
            $status === 401 || $status === 403 => new self('The CRM refused this app\'s token. Ask IT to check CRM_HRIS_API_TOKEN.', $status),
            $status === 404 => new self('The CRM has no commission record for this agent and month.', $status),
            $status >= 500 => new self('The CRM had an error answering. Try again shortly.', $status),
            $reason !== null => new self("The CRM rejected the request (HTTP {$status}): {$reason}", $status),
            default => new self("The CRM rejected the request (HTTP {$status}).", $status),
        };
    }

    /**
     * The explanation out of a rejection body, if there is one.
     *
     * Field errors are preferred over the summary line: a validation failure
     * answers "the given data was invalid" at the top and names the actual
     * field underneath, and only the second half is worth reading.
     *
     * Anything unparseable gives null rather than a guess — half a JSON blob
     * on an agent's screen is worse than no detail at all.
     */
    protected static function reasonFrom(?string $body): ?string
    {
        if ($body === null || trim($body) === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            return null;
        }

        $parts = [];

        foreach ((array) ($decoded['errors'] ?? []) as $messages) {
            foreach ((array) $messages as $message) {
                if (is_string($message) && trim($message) !== '') {
                    $parts[] = trim($message);
                }
            }
        }

        if ($parts === []) {
            foreach (['message', 'error', 'detail', 'reason'] as $key) {
                $value = $decoded[$key] ?? null;

                if (is_string($value) && trim($value) !== '') {
                    $parts[] = trim($value);
                    break;
                }
            }
        }

        if ($parts === []) {
            return null;
        }

        // Capped: this reaches a page, and a CRM that answers with an essay
        // should not push the rest of the row off the screen.
        return str(implode(' ', array_unique($parts)))->squish()->limit(200)->toString();
    }

    public static function malformed(string $detail): self
    {
        return new self('The CRM replied with something this app could not read: ' . $detail);
    }
}
