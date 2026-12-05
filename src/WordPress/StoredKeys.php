<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\WordPress\Import\StoredSecret;

/**
 * Client ID and client secret of the DigiKey app (developer.digikey.com › My Apps, Production, «Product Information V4»),
 * each in the modeller's sealed store (D-951, D-1409); constants in wp-config.php go first (D-944).
 */
final class StoredKeys
{
    private readonly StoredSecret $id;
    private readonly StoredSecret $secret;

    public function __construct()
    {
        $this->id     = new StoredSecret('taxmod_digikey_client_id', 'digikey', 'TAXDIGIKEY_CLIENT_ID');
        $this->secret = new StoredSecret('taxmod_digikey_client_secret', 'digikey', 'TAXDIGIKEY_CLIENT_SECRET');
    }

    /** @return array{0: string, 1: string}|null client ID and secret, when both are there */
    public function pair(): ?array
    {
        $id     = $this->id->value();
        $secret = $this->secret->value();

        return $id === null || $secret === null || $id === '' || $secret === '' ? null : [$id, $secret];
    }

    public function fromConstant(): bool
    {
        return $this->id->slot()->fromConstant() && $this->secret->slot()->fromConstant();
    }

    public function isStored(): bool
    {
        return $this->id->slot()->isStored() || $this->secret->slot()->isStored();
    }

    /** true when a value is stored but no longer opens — the salts in wp-config.php changed */
    public function broken(): bool
    {
        return $this->id->slot()->broken() || $this->secret->slot()->broken();
    }

    /** An empty value keeps the stored one. Caller has checked capability and nonce and sanitized. */
    public function save(#[\SensitiveParameter] string $id, #[\SensitiveParameter] string $secret): void
    {
        $this->id->save($id);
        $this->secret->save($secret);
    }

    public function forget(): void
    {
        $this->id->forget();
        $this->secret->forget();
    }
}
