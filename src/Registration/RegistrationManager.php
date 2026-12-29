<?php

declare(strict_types=1);

namespace Hofmatic\AI\Registration;

use Hofmatic\AI\Client;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;

final readonly class RegistrationManager
{
    private const TABLE = 'hofmatic_ai_registrations';
    private const CONTEXT = ['instance_id', 'connection_id', 'environment'];
    private const IDENTITY = [...self::CONTEXT, 'organization_ref', 'issuer'];

    public function __construct(private Client $client) {}

    private function table(): ?Builder
    {
        if (! app()->bound('db') || ! app('db')->connection()->getSchemaBuilder()->hasTable(self::TABLE)) {
            return null;
        }

        return app('db')->table(self::TABLE)->useWritePdo();
    }

    private function credential(): string
    {
        return hash('sha256', rtrim((string) config('hofmatic-ai.url'), '/')."\0".config('hofmatic-ai.key'));
    }

    private function checkConfiguration(): void
    {
        if (! $this->client->matches((string) config('hofmatic-ai.url'), (string) config('hofmatic-ai.key'))) {
            throw new RegistrationRequired('Herstart de toepassing en de workers na een wijziging van de HofmaticAI-configuratie.');
        }
    }

    private function local(): ?object
    {
        return $this->table()?->where('credential', $this->credential())->first();
    }

    /** Once setup is used, a missing or changed credential must not enable legacy secrets. */
    public function managed(): bool
    {
        return $this->table()?->exists() ?? false;
    }

    public function status(): string
    {
        return $this->local()?->status ?? ($this->managed() ? 'mismatch' : 'missing');
    }

    public function ready(): bool
    {
        return $this->status() === 'active';
    }

    public function guidance(): string
    {
        return match ($this->status()) {
            'pending' => 'Vraag de beheerder de herkenningscode bij API-sleutels te controleren, de aanvraag goed te keuren en de setup opnieuw uit te voeren.',
            'blocked' => 'Vraag de beheerder de API-sleutel, rechten en serverklok te controleren en php artisan hofmatic-ai:setup opnieuw uit te voeren.',
            'denied', 'revoked', 'expired' => 'De koppeling is geweigerd, ingetrokken of verlopen. Vraag de beheerder de registratie te controleren en zo nodig php artisan hofmatic-ai:setup --reset uit te voeren.',
            'mismatch' => 'Vraag de beheerder het installatieadres en de API-sleutel te controleren en php artisan hofmatic-ai:setup opnieuw uit te voeren.',
            default => 'Vraag de beheerder php artisan migrate en php artisan hofmatic-ai:setup uit te voeren.',
        };
    }

    private function active(): ?object
    {
        $this->checkConfiguration();
        $row = $this->local();
        if (! $row && ! $this->managed()) {
            return null;
        }
        if ($row?->status !== 'active') {
            throw new RegistrationRequired($this->guidance());
        }

        return $row;
    }

    public function identity(): array
    {
        $row = $this->active();
        if ($row) {
            return $this->readIdentity($row);
        }
        $identity = [];
        foreach (self::IDENTITY as $name) {
            $identity[$name] = (string) config('hofmatic-ai.'.$name);
            if (blank($identity[$name])) {
                throw new RegistrationRequired($this->guidance());
            }
        }

        return $identity;
    }

    private function readIdentity(object $row): array
    {
        return json_decode(Crypt::decryptString($row->identity), true, flags: JSON_THROW_ON_ERROR);
    }

    private function legacy(string $name): string
    {
        $resolver = config('hofmatic-ai.'.$name.'_resolver');
        $value = $resolver === null ? config('hofmatic-ai.'.$name) : $resolver();
        if ($value instanceof \Stringable) {
            $value = (string) $value;
        }
        if (! is_string($value) || blank($value)) {
            throw new RegistrationRequired($this->guidance());
        }

        return $value;
    }

    public function privateKey(): string
    {
        $row = $this->active();

        return $row ? Crypt::decryptString($row->private_key) : $this->legacy('approval_private_key');
    }

    public function requireInteractive(bool $reads): array
    {
        $identity = $this->identity();
        if (! $this->managed()) {
            $this->legacy('approval_private_key');
            if ($reads) {
                $this->legacy('worker_key');
            }
        }

        return $identity;
    }

    private function fields(array $data, array $names): array
    {
        $fields = [];
        foreach ($names as $field) {
            $value = $data[$field] ?? null;
            if (! is_string($value) || trim($value) === '' || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new ProtocolException('Ongeldige registratiegegevens.');
            }
            $fields[$field] = $value;
        }

        return $fields;
    }

    /** The private key is durably encrypted before the first registration request. */
    public function setup(string $name = 'Laravel', bool $reset = false): array
    {
        $this->checkConfiguration();
        if (! extension_loaded('sodium')) {
            throw new RegistrationRequired('Activeer de PHP-extensie Sodium voor deze koppeling.');
        }
        if (trim($name) !== $name || $name === '' || mb_strlen($name) > 80 || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
            throw new RegistrationRequired('Gebruik een toepassingsnaam van 1 tot 80 tekens.');
        }
        $table = $this->table() ?? throw new RegistrationRequired('Voer eerst php artisan migrate uit.');
        $context = $this->fields($this->client->get('context'), self::CONTEXT);
        $scope = hash('sha256', rtrim((string) config('hofmatic-ai.url'), '/')."\0".implode("\0", $context));
        $credential = $this->credential();
        $query = $table->where('scope', $scope);
        $row = $query->first();
        if ($reset && ! in_array($row?->status, ['denied', 'expired', 'revoked'], true)) {
            throw new RegistrationRequired('Alleen een geweigerde, verlopen of ingetrokken aanvraag kan worden vervangen. Voer de setup zonder --reset uit.');
        }
        if ($reset) {
            $fresh = $this->exchange($row, $context);
            if (! in_array($fresh['status'], ['denied', 'expired', 'revoked'], true)) {
                throw new RegistrationRequired('De status is gewijzigd. Voer de setup zonder --reset uit.');
            }
        }
        if (! $row || $reset) {
            $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
            try {
                $values = [
                    'scope' => $scope, 'credential' => $credential, 'status' => 'blocked', 'name' => $name,
                    'private_key' => Crypt::encryptString(base64_encode($secret)),
                    'identity' => Crypt::encryptString(json_encode($context, JSON_THROW_ON_ERROR)),
                    'created_at' => now(), 'updated_at' => now(),
                ];
                if ($reset) {
                    if (! $this->current($row)->update($values + ['registration_id' => null, 'worker_token' => null, 'worker_expires_at' => null])) {
                        throw new RegistrationRequired('De registratie is intussen gewijzigd. Voer de setup zonder --reset uit.');
                    }
                } else {
                    $query->insertOrIgnore($values);
                }
            } finally {
                sodium_memzero($secret);
            }
            $row = $query->first() ?? throw new RegistrationRequired('Het installatieadres en de eerder vastgelegde koppeling komen niet meer overeen.');
        }
        $data = $this->exchange($row, $context);
        $identity = $context + $this->fields($data, ['organization_ref', 'issuer']);
        if (! $this->current($row)->update([
            'credential' => $credential, 'registration_id' => $data['id'], 'status' => $data['status'],
            'identity' => Crypt::encryptString(json_encode($identity, JSON_THROW_ON_ERROR)),
            'worker_token' => null, 'worker_expires_at' => null, 'updated_at' => now(),
        ])) {
            throw new RegistrationRequired('De registratie is intussen gewijzigd. Voer de setup opnieuw uit.');
        }

        return ['status' => $data['status'], 'name' => $row->name, 'fingerprint' => $data['fingerprint']];
    }

    // Every successful setup re-encrypts the identity with a fresh IV. Stale responses
    // cannot overwrite a concurrent setup, even when both started with the same status.
    private function current(object $row): Builder
    {
        return $this->table()->where('scope', $row->scope)->where('credential', $row->credential)
            ->where('status', $row->status)->where('identity', $row->identity);
    }

    private function exchange(object $row, array $context): array
    {
        $payload = $this->proof($row, $context);
        $fingerprint = hash('sha256', base64_decode($payload['public_key'], true));
        $data = $this->client->registerWorker($payload);
        if (! is_string($data['id'] ?? null) || ! preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/', $data['id'])
            || ($row->registration_id && $row->registration_id !== $data['id'])
            || ($data['fingerprint'] ?? null) !== $fingerprint
            || ! in_array($data['status'] ?? null, ['pending', 'active', 'denied', 'revoked', 'expired'], true)) {
            throw new ProtocolException('De registratie kon niet worden gecontroleerd.');
        }

        return $data;
    }

    private function proof(object $row, array $context, ?string $id = null): array
    {
        $secret = base64_decode(Crypt::decryptString($row->private_key), true);
        if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RegistrationRequired('De lokale registratie is ongeldig.');
        }
        try {
            $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
            $timestamp = now()->timestamp;
            $nonce = bin2hex(random_bytes(16));
            $message = implode("\n", [
                'hofmatic-worker-v1', $id === null ? 'register' : 'token',
                $context['instance_id'], $context['connection_id'], $context['environment'],
                $id ?? $public, $id === null ? $row->name : '', $timestamp, $nonce,
            ]);

            return [
                ...($id === null ? ['public_key' => $public, 'name' => $row->name] : []),
                'timestamp' => $timestamp, 'nonce' => $nonce,
                'signature' => base64_encode(sodium_crypto_sign_detached($message, $secret)),
            ];
        } finally {
            sodium_memzero($secret);
        }
    }

    public function workerToken(): string
    {
        $row = $this->active();
        if (! $row) {
            return $this->legacy('worker_key');
        }
        if ($row->worker_token && $row->worker_expires_at > now()->timestamp + 30) {
            return Crypt::decryptString($row->worker_token);
        }
        $query = $this->current($row);
        $proof = $this->proof($row, $this->readIdentity($row), $row->registration_id);
        try {
            $data = $this->client->registerWorker($proof, $row->registration_id);
        } catch (ApiException $error) {
            if (in_array($error->status, [401, 403, 404, 410], true)) {
                $query->update(['status' => 'blocked', 'worker_token' => null, 'worker_expires_at' => null, 'updated_at' => now()]);
                throw new RegistrationRequired($this->guidance());
            }

            throw $error;
        }
        $token = $data['token'] ?? null;
        $expires = $data['expires_at'] ?? null;
        if (! is_string($token) || ! preg_match('/\A[\x21-\x7e]{1,4096}\z/', $token)
            || ! is_string($expires) || ! preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|\+00:00)\z/', $expires)
            || ($until = strtotime($expires)) <= now()->timestamp || $until > now()->timestamp + 300) {
            throw new ProtocolException('Ongeldige tijdelijke workerautorisatie.');
        }
        if (! $query->update(['worker_token' => Crypt::encryptString($token), 'worker_expires_at' => $until, 'updated_at' => now()])) {
            throw new RegistrationRequired($this->guidance());
        }

        return $token;
    }
}
