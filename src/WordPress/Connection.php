<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;

/**
 * What the connection keeps: client ID and secret of the app, and the tokens of the account's grant (3-legged OAuth), all
 * sealed in the modeller's vault (D-951; ID and secret may come from wp-config.php, D-944). Only the ends of the tokens stand
 * in a plain option, so the tab can say how long the grant holds without opening the vault.
 */
final class Connection
{
    private const TIMES = 'taxmod_digikey_token_times';

    /** The app's keys — the same two the search has used since 0.0.1. */
    public function app(): StoredSecrets
    {
        return new StoredSecrets(
            new StoredSecret('taxmod_digikey_client_id', 'digikey', 'TAXDIGIKEY_CLIENT_ID'),
            new StoredSecret('taxmod_digikey_client_secret', 'digikey', 'TAXDIGIKEY_CLIENT_SECRET'),
        );
    }

    /** Both tokens in one sealed JSON text: they are only ever used together. */
    private function sealed(): StoredSecret
    {
        return new StoredSecret('taxmod_digikey_tokens', 'digikey');
    }

    /** @return array{access: string, refresh: string, access_ends: int, refresh_ends: int}|null */
    public function tokens(): ?array
    {
        $tokens = json_decode((string) $this->sealed()->value(), true);

        if (! is_array($tokens) || ! is_string($tokens['access'] ?? null) || $tokens['access'] === '') {
            return null;
        }

        return ['access' => $tokens['access'], 'refresh' => is_string($tokens['refresh'] ?? null) ? $tokens['refresh'] : ''] + $this->times();
    }

    /** @return array{access_ends: int, refresh_ends: int} */
    public function times(): array
    {
        $times = get_option(self::TIMES, []);
        $times = is_array($times) ? $times : [];

        return ['access_ends' => (int) ($times['access_ends'] ?? 0), 'refresh_ends' => (int) ($times['refresh_ends'] ?? 0)];
    }

    /** @param array{access: string, refresh: string, access_ends: int, refresh_ends: int} $tokens */
    public function keep(#[\SensitiveParameter] array $tokens): void
    {
        $this->sealed()->save((string) json_encode(['access' => $tokens['access'], 'refresh' => $tokens['refresh']]));
        update_option(self::TIMES, ['access_ends' => $tokens['access_ends'], 'refresh_ends' => $tokens['refresh_ends']], false);
    }

    /** A grant is stored and its refresh token has not run out. */
    public function isConnected(): bool
    {
        $ends = $this->times()['refresh_ends'];

        return $this->sealed()->slot()->isStored() && ($ends === 0 || $ends > time());
    }

    /** Drops the grant (the app keys stay). */
    public function disconnect(): void
    {
        $this->sealed()->forget();
        delete_option(self::TIMES);
    }
}
