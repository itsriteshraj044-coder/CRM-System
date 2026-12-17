<?php
declare(strict_types=1);

namespace App\Services\Meta;

use App\Core\DB;
use App\Core\Http;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Meta Graph API client (official endpoints only).
 *  - App credentials (App ID / App Secret) are platform-level, configured by the super admin, stored encrypted.
 *  - User / Page access tokens are per organization and passed in per call; they are never logged.
 *  - Every call adds appsecret_proof and is recorded in meta_api_logs (endpoint, status, error code, duration).
 */
final class MetaClient
{
    /** Permissions requested during Facebook Login (least privilege for Lead Ads retrieval). */
    public const SCOPES = [
        'pages_show_list' => 'List the Facebook Pages the user manages',
        'pages_read_engagement' => 'Read Page metadata required to list lead forms',
        'pages_manage_metadata' => 'Subscribe the Page to the app\'s leadgen webhook',
        'pages_manage_ads' => 'Read lead generation forms of the Page',
        'leads_retrieval' => 'Retrieve lead data submitted to Lead Ads forms',
        'business_management' => 'Access Pages owned through a Business Manager (optional, needed for Business-owned Pages)',
        'ads_read' => 'Read campaign / ad set / ad names for attribution (optional)',
    ];

    public static function version(): string
    {
        $v = (string) Settings::platform('meta.graph_version', 'v24.0');
        return preg_match('/^v\d+\.\d+$/', $v) ? $v : 'v24.0';
    }

    public static function appId(): string
    {
        return (string) Settings::platform('meta.app_id', '');
    }

    public static function appSecret(): string
    {
        return (string) Settings::platform('meta.app_secret', '');
    }

    public static function configured(): bool
    {
        return self::appId() !== '' && self::appSecret() !== '';
    }

    public static function appToken(): string
    {
        return self::appId() . '|' . self::appSecret();
    }

    public static function redirectUri(): string
    {
        return url('/integrations/meta/callback');
    }

    public static function webhookUrl(): string
    {
        return url('/webhooks/meta');
    }

    /** Build the Facebook Login dialog URL. Uses a Facebook Login for Business configuration when set. */
    public static function loginUrl(string $state): string
    {
        $params = [
            'client_id' => self::appId(),
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
            'response_type' => 'code',
        ];
        $configId = (string) Settings::platform('meta.login_config_id', '');
        if ($configId !== '') {
            $params['config_id'] = $configId;
            $params['override_default_response_type'] = 'true';
        } else {
            $scopes = (array) (Settings::platform('meta.scopes') ?: ['pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'pages_manage_ads', 'leads_retrieval', 'business_management']);
            $params['scope'] = implode(',', $scopes);
            $params['auth_type'] = 'rerequest';
        }
        return 'https://www.facebook.com/' . self::version() . '/dialog/oauth?' . http_build_query($params);
    }

    /**
     * Perform a Graph API call. Throws MetaApiException on errors.
     * @param string|null $token user/page/app token; appsecret_proof added automatically for user/page tokens.
     */
    public static function call(string $method, string $path, array $params = [], ?string $token = null, ?int $orgId = null): array
    {
        $url = 'https://graph.facebook.com/' . self::version() . '/' . ltrim($path, '/');
        if ($token !== null) {
            $params['access_token'] = $token;
            if (!str_contains($token, '|') && self::appSecret() !== '') {
                $params['appsecret_proof'] = hash_hmac('sha256', $token, self::appSecret());
            }
        }
        $start = microtime(true);
        $res = strtoupper($method) === 'GET'
            ? Http::get($url, $params, ['timeout' => 25])
            : Http::request(strtoupper($method), $url, ['form' => $params, 'timeout' => 25]);
        $ms = (int) round((microtime(true) - $start) * 1000);
        $json = is_array($res['json']) ? $res['json'] : [];
        $err = $json['error'] ?? null;
        try {
            DB::insert('meta_api_logs', [
                'organization_id' => $orgId ?? (Tenant::has() ? Tenant::id() : null),
                'method' => strtoupper($method),
                'endpoint' => mb_substr(preg_replace('/\d{6,}/', '{id}', strtok($path, '?')), 0, 255),
                'status_code' => $res['status'],
                'error_code' => $err['code'] ?? null,
                'error_message' => $err ? mb_substr((string) ($err['message'] ?? ''), 0, 1000) : ($res['error'] ? mb_substr($res['error'], 0, 1000) : null),
                'duration_ms' => $ms,
                'created_at' => DB::now(),
            ]);
        } catch (\Throwable) {
            // logging must never break ingestion
        }
        if ($res['status'] === 0) {
            throw new MetaApiException('Could not reach graph.facebook.com: ' . ($res['error'] ?? 'network error'), 0, null, true);
        }
        if ($err || $res['status'] >= 400) {
            $code = (int) ($err['code'] ?? $res['status']);
            $sub = isset($err['error_subcode']) ? (int) $err['error_subcode'] : null;
            $transient = (bool) ($err['is_transient'] ?? false) || in_array($code, [1, 2, 4, 17, 32, 341, 368, 613, 80001], true) || $res['status'] >= 500;
            throw new MetaApiException((string) ($err['message'] ?? 'Graph API HTTP ' . $res['status']), $code, $sub, $transient);
        }
        return $json;
    }

    /** Follow cursor pagination (data + paging.next) up to $maxPages. */
    public static function paginate(string $path, array $params, string $token, int $maxPages = 20, ?int $orgId = null): array
    {
        $all = [];
        $res = self::call('GET', $path, $params, $token, $orgId);
        $pages = 1;
        while (true) {
            array_push($all, ...($res['data'] ?? []));
            $after = $res['paging']['cursors']['after'] ?? null;
            if (empty($res['paging']['next']) || !$after || $pages >= $maxPages) {
                break;
            }
            $res = self::call('GET', $path, $params + ['after' => $after], $token, $orgId);
            $pages++;
        }
        return $all;
    }

    // ---------------- OAuth ----------------

    /** Exchange an authorization code for a long-lived (~60 day) user token. */
    public static function exchangeCode(string $code): array
    {
        $short = self::call('GET', 'oauth/access_token', [
            'client_id' => self::appId(), 'client_secret' => self::appSecret(), 'redirect_uri' => self::redirectUri(), 'code' => $code,
        ]);
        $long = self::call('GET', 'oauth/access_token', [
            'grant_type' => 'fb_exchange_token', 'client_id' => self::appId(), 'client_secret' => self::appSecret(), 'fb_exchange_token' => $short['access_token'],
        ]);
        return [
            'access_token' => $long['access_token'],
            'expires_at' => isset($long['expires_in']) ? gmdate('Y-m-d H:i:s', time() + (int) $long['expires_in']) : null,
        ];
    }

    public static function debugToken(string $token): array
    {
        return self::call('GET', 'debug_token', ['input_token' => $token], self::appToken())['data'] ?? [];
    }

    // ---------------- Pages / forms / leads ----------------

    public static function me(string $userToken): array
    {
        return self::call('GET', 'me', ['fields' => 'id,name'], $userToken);
    }

    public static function grantedScopes(string $userToken): array
    {
        $out = [];
        foreach (self::call('GET', 'me/permissions', [], $userToken)['data'] ?? [] as $p) {
            if (($p['status'] ?? '') === 'granted') {
                $out[] = $p['permission'];
            }
        }
        return $out;
    }

    public static function pages(string $userToken): array
    {
        return self::paginate('me/accounts', ['fields' => 'id,name,category,access_token,tasks,picture{url},instagram_business_account{id,username}', 'limit' => 100], $userToken, 10);
    }

    public static function subscribePage(string $pageId, string $pageToken): bool
    {
        $res = self::call('POST', $pageId . '/subscribed_apps', ['subscribed_fields' => 'leadgen'], $pageToken);
        return (bool) ($res['success'] ?? false);
    }

    public static function unsubscribePage(string $pageId, string $pageToken): void
    {
        self::call('DELETE', $pageId . '/subscribed_apps', [], $pageToken);
    }

    public static function pageSubscribed(string $pageId, string $pageToken): bool
    {
        foreach (self::call('GET', $pageId . '/subscribed_apps', [], $pageToken)['data'] ?? [] as $app) {
            if ((string) ($app['id'] ?? '') === self::appId() && in_array('leadgen', (array) ($app['subscribed_fields'] ?? []), true)) {
                return true;
            }
        }
        return false;
    }

    public static function forms(string $pageId, string $pageToken): array
    {
        return self::paginate($pageId . '/leadgen_forms', ['fields' => 'id,name,status,locale,questions,created_time', 'limit' => 100], $pageToken, 10);
    }

    public const LEAD_FIELDS = 'id,created_time,field_data,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,is_organic,platform,custom_disclaimer_responses';

    public static function lead(string $leadgenId, string $pageToken): array
    {
        return self::call('GET', $leadgenId, ['fields' => self::LEAD_FIELDS], $pageToken);
    }

    /** Leads of a form created after $sinceUnix (reconciliation). */
    public static function formLeads(string $formId, string $pageToken, int $sinceUnix, int $maxPages = 20): array
    {
        return self::paginate($formId . '/leads', [
            'fields' => self::LEAD_FIELDS, 'limit' => 100,
            'filtering' => json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $sinceUnix]]),
        ], $pageToken, $maxPages);
    }

    // ---------------- App-level webhook subscription (super admin) ----------------

    public static function subscribeAppWebhook(): array
    {
        return self::call('POST', self::appId() . '/subscriptions', [
            'object' => 'page', 'callback_url' => self::webhookUrl(), 'fields' => 'leadgen',
            'verify_token' => (string) Settings::platform('meta.webhook_verify_token'), 'include_values' => 'true',
        ], self::appToken());
    }

    public static function appSubscriptions(): array
    {
        return self::call('GET', self::appId() . '/subscriptions', [], self::appToken())['data'] ?? [];
    }
}
