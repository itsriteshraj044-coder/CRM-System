<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\View;
use App\Services\Audit;
use App\Services\Campaigns;

/**
 * Marketing opt-out link from campaign emails: /u/{token}. The token is an HMAC (APP_KEY) of organization + channel +
 * address, so it cannot be forged or used for another address. GET shows a confirmation, POST (CSRF) records the
 * opt-out inside that organization. Opt-outs are honoured even when the organization later disables the module.
 */
final class UnsubscribeController extends Controller
{
    private function resolve(string $token): array
    {
        $t = Campaigns::parseUnsubscribeToken($token);
        $org = $t ? DB::first('SELECT id, name, primary_color, favicon_path FROM organizations WHERE id = ? AND deleted_at IS NULL', [$t['organization_id']]) : null;
        if (!$t || !$org) {
            throw new HttpException(404, 'This unsubscribe link is invalid.');
        }
        return [$t, $org];
    }

    private function page(string $token, array $t, array $org, bool $done): Response
    {
        $html = View::render('public/unsubscribe', [
            'title' => 'Unsubscribe', 'token' => $token, 'org' => $org, 'channel' => $t['channel'],
            'address' => self::mask($t['address'], $t['channel']), 'done' => $done,
        ]);
        return Response::html($html)->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Cache-Control', 'no-store');
    }

    public function show(Request $request, int|string $token): Response
    {
        [$t, $org] = $this->resolve((string) $token);
        $done = Tenant::run((int) $org['id'], fn () => Campaigns::isUnsubscribed($t['channel'], $t['address']));
        return $this->page((string) $token, $t, $org, $done);
    }

    public function confirm(Request $request, int|string $token): Response
    {
        [$t, $org] = $this->resolve((string) $token);
        Tenant::run((int) $org['id'], function () use ($t) {
            if (!Campaigns::isUnsubscribed($t['channel'], $t['address'])) {
                Campaigns::unsubscribe($t['channel'], $t['address'], 'link');
                Audit::log('marketing.unsubscribed', null, null, 'Recipient ' . self::mask($t['address'], $t['channel']) . ' unsubscribed from ' . Campaigns::CHANNELS[$t['channel']] . ' marketing');
            }
        });
        return $this->page((string) $token, $t, $org, true);
    }

    /** "pr***@example.com" / "*******3210" so the page does not echo the full address. */
    public static function mask(string $address, string $channel): string
    {
        if ($channel === 'email' && str_contains($address, '@')) {
            [$user, $domain] = explode('@', $address, 2);
            return mb_substr($user, 0, 2) . str_repeat('*', max(1, min(6, mb_strlen($user) - 2))) . '@' . $domain;
        }
        return str_repeat('*', max(0, strlen($address) - 4)) . substr($address, -4);
    }
}
