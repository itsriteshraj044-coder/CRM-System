<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Validator;
use App\Services\Audit;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;

/** Super admin: platform Meta App credentials, webhook registration and App Review guidance. */
final class MetaSettingsController extends Controller
{
    protected string $layout = 'layouts/admin';

    public function index(Request $request): Response
    {
        $subscriptions = null;
        $subError = null;
        if (MetaClient::configured() && $request->str('check') === '1') {
            try {
                $subscriptions = MetaClient::appSubscriptions();
            } catch (MetaApiException $e) {
                $subError = $e->getMessage();
            }
        }
        return $this->view('admin/meta/index', [
            'title' => 'Meta App & Webhooks',
            'appId' => MetaClient::appId(),
            'hasSecret' => MetaClient::appSecret() !== '',
            'secretMasked' => Crypto::mask(MetaClient::appSecret()),
            'version' => MetaClient::version(),
            'configId' => (string) Settings::platform('meta.login_config_id', ''),
            'scopes' => (array) (Settings::platform('meta.scopes') ?: ['pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'pages_manage_ads', 'leads_retrieval', 'business_management']),
            'verifyToken' => (string) Settings::platform('meta.webhook_verify_token', ''),
            'verifiedAt' => Settings::platform('meta.webhook_verified_at'),
            'lastWebhook' => Settings::platform('meta.last_webhook_at'),
            'webhookUrl' => MetaClient::webhookUrl(),
            'redirectUri' => MetaClient::redirectUri(),
            'https' => str_starts_with((string) config('app.url'), 'https://'),
            'subscriptions' => $subscriptions,
            'subError' => $subError,
            'connectedOrgs' => (int) DB::value('SELECT COUNT(DISTINCT organization_id) FROM meta_accounts'),
            'connectedPages' => (int) DB::value('SELECT COUNT(*) FROM meta_pages WHERE is_selected = 1'),
        ]);
    }

    public function update(Request $request): Response
    {
        $data = Validator::validate($request->all(), [
            'app_id' => 'nullable|regex:/^\d{5,20}$/', 'app_secret' => 'nullable|max:200', 'graph_version' => 'required|regex:/^v\d{1,2}\.\d$/',
            'login_config_id' => 'nullable|regex:/^\d{5,25}$/', 'scopes' => 'nullable|array',
        ], ['app_id' => 'App ID', 'graph_version' => 'Graph API version', 'login_config_id' => 'Login configuration ID']);
        Settings::setPlatform('meta.app_id', (string) ($data['app_id'] ?? ''));
        if (!empty($data['app_secret'])) {
            Settings::setPlatform('meta.app_secret', $data['app_secret'], true);
        }
        Settings::setPlatform('meta.graph_version', $data['graph_version']);
        Settings::setPlatform('meta.login_config_id', (string) ($data['login_config_id'] ?? ''));
        $scopes = array_values(array_intersect((array) ($data['scopes'] ?? []), array_keys(MetaClient::SCOPES)));
        foreach (['pages_show_list', 'leads_retrieval', 'pages_manage_metadata'] as $required) {
            if (!in_array($required, $scopes, true)) {
                $scopes[] = $required;
            }
        }
        Settings::setPlatform('meta.scopes', $scopes);
        Audit::log('platform.meta_settings', null, null, 'Updated Meta App settings', ['app_id' => $data['app_id'] ?? '', 'graph_version' => $data['graph_version'], 'secret_changed' => !empty($data['app_secret']), 'scopes' => $scopes]);

        $msg = 'Meta settings saved.';
        if ($request->bool('register_webhook') && MetaClient::configured()) {
            try {
                MetaClient::subscribeAppWebhook();
                $msg .= ' Webhook subscription registered with Meta (object: page, field: leadgen).';
            } catch (MetaApiException $e) {
                return $this->redirect('/admin/meta', $msg . ' But webhook registration failed: ' . $e->getMessage(), 'warning');
            }
        }
        return $this->redirect('/admin/meta', $msg);
    }

    public function rotateVerifyToken(Request $request): Response
    {
        Settings::setPlatform('meta.webhook_verify_token', Crypto::randomToken(24), true);
        Settings::setPlatform('meta.webhook_verified_at', '');
        Audit::log('platform.meta_verify_token_rotated', null, null, 'Rotated Meta webhook verify token');
        return $this->redirect('/admin/meta', 'Verify token rotated. Update it in the Meta App dashboard (Webhooks → Page → Edit subscription) or click “Save & register webhook”.', 'warning');
    }
}
