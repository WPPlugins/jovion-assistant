<?php
/**
 * JOVION Hub Connect — pairing-token lifecycle (CLIENT side).
 *
 * Mints scoped pairing tokens a hub uses to read this site's status,
 * validates incoming bearer tokens in (near) constant time, enforces
 * scopes, and supports revocation. The client stores ONLY the SHA-256
 * hash of each token, never the plaintext. Storage is injectable; the
 * default store uses the jovion_hub_pairings option.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 */

if (!defined('ABSPATH')) exit;

interface Jovion_Hub_Pairing_Store {
    public function load(): array;
    public function save(array $records): void;
}

/** Production store: the 'jovion_hub_pairings' WP option. */
class Jovion_Hub_Option_Store implements Jovion_Hub_Pairing_Store {
    const OPTION = 'jovion_hub_pairings';
    public function load(): array {
        $v = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        return is_array($v) ? $v : [];
    }
    public function save(array $records): void {
        if (function_exists('update_option')) {
            update_option(self::OPTION, $records, false);
        }
    }
}

class Jovion_Assistant_Hub_Pairing {

    const PREFIX = 'JOVION-HUB-';

    /** @var Jovion_Hub_Pairing_Store */
    private $store;

    public function __construct(?Jovion_Hub_Pairing_Store $store = null) {
        $this->store = $store ?: new Jovion_Hub_Option_Store();
    }

    /**
     * Generate a new pairing token. Returns ['id' => ..., 'token' => plaintext].
     * The plaintext is shown to the operator ONCE; only its hash is stored.
     *
     * @param string   $label  Human label for the hub being paired.
     * @param string[] $scopes e.g. ['status:read'].
     */
    public function generate(string $label, array $scopes): array {
        $raw = self::PREFIX . self::b64url(random_bytes(32));
        $id  = bin2hex(random_bytes(8));

        $records = $this->store->load();
        $records[$id] = [
            'id'        => $id,
            'label'     => $label !== '' ? $label : 'Hub',
            'hash'      => hash('sha256', $raw),
            'scopes'    => array_values(array_unique(array_map('strval', $scopes))),
            'created'   => time(),
            'last_seen' => 0,
            'revoked'   => false,
        ];
        $this->store->save($records);

        return ['id' => $id, 'token' => $raw];
    }

    /**
     * Validate a presented bearer token. Returns the matching pairing
     * record (without its hash) on success, or false.
     *
     * Compares against every stored record with hash_equals() and no
     * early return, so neither match position nor revoked-vs-absent is
     * revealed by timing.
     *
     * @return array|false
     */
    public function validate(string $presented) {
        $candidate = hash('sha256', trim($presented));

        $match = false;
        foreach ($this->store->load() as $rec) {
            $equal = hash_equals((string) ($rec['hash'] ?? ''), $candidate);
            if ($equal && empty($rec['revoked'])) {
                $match = $rec; // keep scanning; do not break
            }
        }
        if ($match === false) {
            return false;
        }

        // Touch last_seen.
        $records = $this->store->load();
        if (isset($records[$match['id']])) {
            $records[$match['id']]['last_seen'] = time();
            $this->store->save($records);
            $match['last_seen'] = $records[$match['id']]['last_seen'];
        }

        unset($match['hash']);
        return $match;
    }

    /** True if a validated pairing record carries the given scope. */
    public function has_scope($pairing, string $scope): bool {
        return is_array($pairing) && in_array($scope, $pairing['scopes'] ?? [], true);
    }

    /** Revoke a pairing by id. Instant disconnect (validation will now fail). */
    public function revoke(string $id): bool {
        $records = $this->store->load();
        if (!isset($records[$id])) {
            return false;
        }
        $records[$id]['revoked'] = true;
        $this->store->save($records);
        return true;
    }

    /** Active pairings for display (hashes stripped). */
    public function listing(): array {
        $out = [];
        foreach ($this->store->load() as $rec) {
            if (!empty($rec['revoked'])) {
                continue;
            }
            unset($rec['hash']);
            $out[] = $rec;
        }
        return $out;
    }

    private static function b64url(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
