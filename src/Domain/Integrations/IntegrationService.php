<?php
declare(strict_types=1);

namespace App\Domain\Integrations;

use App\Core\Crypto;
use App\Core\Database;

/**
 * Credenciales de WhatsApp y Mercado Pago por empresa.
 * Los datos no secretos van en settings (JSON); los tokens, cifrados en secrets. Nunca se devuelven completos a la interfaz.
 */
final class IntegrationService
{
    public const PROVIDERS = ['whatsapp', 'mercadopago'];
    public const SECRET_FIELDS = [
        'whatsapp' => ['access_token', 'app_secret'],
        'mercadopago' => ['access_token', 'webhook_secret'],
    ];

    public function __construct(private Database $db, private Crypto $crypto)
    {
    }

    /** @return array{enabled:bool, settings:array, secrets:array, webhook_key:string, verified_at:?string, last_error:?string, configured:bool} */
    public function get(int $orgId, string $provider): array
    {
        $this->assertProvider($provider);
        $row = $this->db->one('SELECT * FROM organization_integrations WHERE organization_id = ? AND provider = ?', [$orgId, $provider]);
        if (!$row) {
            return ['enabled' => false, 'settings' => [], 'secrets' => [], 'webhook_key' => '', 'verified_at' => null, 'last_error' => null, 'configured' => false];
        }
        $secrets = [];
        if ($row['secrets']) {
            try {
                $secrets = json_decode($this->crypto->decrypt((string) $row['secrets']), true) ?: [];
            } catch (\Throwable) {
                $secrets = [];
            }
        }
        $settings = json_decode((string) $row['settings'], true) ?: [];
        $configured = !empty($secrets['access_token']) && ($provider !== 'whatsapp' || !empty($settings['phone_number_id']));
        return ['enabled' => (bool) $row['enabled'] && $configured, 'settings' => $settings, 'secrets' => $secrets, 'webhook_key' => $row['webhook_key'],
            'verified_at' => $row['verified_at'], 'last_error' => $row['last_error'], 'configured' => $configured];
    }

    public function enabled(int $orgId, string $provider): bool
    {
        return $this->get($orgId, $provider)['enabled'];
    }

    /** Empresa dueña de una llave de webhook (la URL que se configura en Meta o Mercado Pago). */
    public function byWebhookKey(string $provider, string $key): ?int
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            return null;
        }
        $id = $this->db->value('SELECT organization_id FROM organization_integrations WHERE provider = ? AND webhook_key = ?', [$provider, $key]);
        return $id ? (int) $id : null;
    }

    /**
     * Guarda la configuración. Un secreto vacío conserva el anterior (la pantalla nunca lo muestra).
     * @param array $settings datos visibles; @param array $secrets tokens nuevos (o '' para conservar)
     */
    public function save(int $orgId, string $provider, bool $enabled, array $settings, array $secrets): void
    {
        $this->assertProvider($provider);
        $current = $this->get($orgId, $provider);
        $merged = $current['secrets'];
        foreach (self::SECRET_FIELDS[$provider] as $f) {
            if (isset($secrets[$f]) && trim((string) $secrets[$f]) !== '') {
                $merged[$f] = trim((string) $secrets[$f]);
            }
        }
        $settings = array_merge($current['settings'], $settings);
        $changedSecrets = array_keys(array_diff_assoc($merged, $current['secrets']));
        $row = ['enabled' => $enabled ? 1 : 0, 'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE),
            'secrets' => $merged ? $this->crypto->encrypt(json_encode($merged)) : null, 'updated_by' => auth()->id(), 'updated_at' => Database::now()];
        if ($current['webhook_key'] === '') {
            $this->db->insert('organization_integrations', $row + ['organization_id' => $orgId, 'provider' => $provider, 'webhook_key' => bin2hex(random_bytes(16))]);
        } else {
            if ($changedSecrets) {
                $row['verified_at'] = null;
            }
            $this->db->update('organization_integrations', $row, ['organization_id' => $orgId, 'provider' => $provider]);
        }
        // En la bitácora solo queda qué cambió, nunca el valor de un secreto.
        app()->audit()->log('integration.updated', 'organization', $orgId, ['enabled' => (bool) $current['enabled']],
            ['provider' => $provider, 'enabled' => $enabled, 'settings' => $settings, 'secrets_changed' => $changedSecrets]);
    }

    public function markResult(int $orgId, string $provider, bool $ok, ?string $error = null): void
    {
        $this->db->update('organization_integrations', ['verified_at' => $ok ? Database::now() : null, 'last_error' => $ok ? null : mb_substr((string) $error, 0, 500)],
            ['organization_id' => $orgId, 'provider' => $provider]);
    }

    /** Últimos 4 caracteres de un secreto, para que el usuario reconozca cuál está guardado. */
    public static function mask(?string $secret): string
    {
        return $secret ? '••••' . substr($secret, -4) : '';
    }

    private function assertProvider(string $provider): void
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException("Proveedor desconocido: $provider");
        }
    }
}
