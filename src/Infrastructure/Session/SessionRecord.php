<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Session;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use ExecKernelApi\Application\Session\SessionSnapshot;

/** Row projections are checked against, not used to reconstruct, the canonical state. */
final class SessionRecord
{
    public function __construct(
        public readonly string $sessionId,
        public readonly ?int $flowId,
        public readonly int $currentNodeId,
        public readonly array $payload,
        public readonly string $lang,
        public readonly int $createdAt,
        public readonly int $updatedAt,
        public readonly int $lastTransitionAt,
        public readonly string $writeVersion,
        public readonly ?string $signature = null,
    ) {
    }

    public static function fromSnapshot(
        SessionSnapshot $snapshot,
        SessionStatePersistenceSerializer $serializer,
        string $writeVersion,
        ?string $signature = null,
    ): self {
        $payload = $serializer->serialize($snapshot->state);
        $payload['session_id'] = $snapshot->sessionId;
        return new self(
            $snapshot->sessionId, $snapshot->state->flowId, $snapshot->state->currentNodeId,
            $payload, $snapshot->lang, $snapshot->state->createdAt, $snapshot->state->updatedAt,
            $snapshot->state->lastTransitionAt, $writeVersion, $signature,
        );
    }

    public static function fromRow(array $row, SessionStatePersistenceSerializer $serializer): self
    {
        try {
            $id = $row['session_id'] ?? null;
            $lang = $row['lang'] ?? null;
            $version = $row['write_version'] ?? null;
            $signature = $row['signature'] ?? null;
            if (!is_string($id) || trim($id) === '' || !is_string($lang)
                || preg_match('//u', $lang) !== 1
                || !is_string($version) || preg_match('/^[a-f0-9]{32}$/D', $version) !== 1
                || ($signature !== null && (!is_string($signature) || $signature === ''))
                || !is_string($row['payload_json'] ?? null)
                || !array_key_exists('flow_id', $row)) {
                throw new InvalidSessionStateException(['reason'=>'session_row_invalid']);
            }
            $payload = $serializer->normalize($serializer->decode($row['payload_json']));
            $serializer->assertSessionId($payload, $id);
            $state = $serializer->deserialize($payload);
            $flowId = $row['flow_id'] === null ? null : self::integer($row['flow_id']);
            if ($flowId !== $state->flowId
                || self::integer($row['current_node_id'] ?? null) !== $state->currentNodeId
                || self::integer($row['created_at'] ?? null) !== $state->createdAt
                || self::integer($row['updated_at'] ?? null) !== $state->updatedAt
                || self::integer($row['last_transition_at'] ?? null) !== $state->lastTransitionAt) {
                throw new InvalidSessionStateException(['reason'=>'session_row_projection_mismatch']);
            }
            return new self(
                $id, $flowId, $state->currentNodeId, $payload, $lang, $state->createdAt,
                $state->updatedAt, $state->lastTransitionAt, $version, $signature,
            );
        } catch (\Throwable $error) {
            // Preserve raw data for diagnosis and never expose its contents.
            throw new InvalidSessionStateException(['reason'=>'session_row_unreadable']);
        }
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value)) return $value;
        if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($int) && (string)$int === $value) return $int;
        }
        throw new InvalidSessionStateException(['reason'=>'session_row_integer_invalid']);
    }

    public function toSessionState(SessionStatePersistenceSerializer $serializer): SessionState
    {
        return $serializer->deserialize($this->payload);
    }

    public function toSessionSnapshot(SessionStatePersistenceSerializer $serializer): SessionSnapshot
    {
        return new SessionSnapshot($this->sessionId, $this->toSessionState($serializer), $this->lang, $this->writeVersion);
    }
}
