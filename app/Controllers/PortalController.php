<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Ticket;
use App\Services\Comm\Mailer;
use App\Services\Helpdesk;
use App\Services\Notifier;
use App\Services\Portal;

/**
 * Public Customer Portal: /portal/{slug}. Clients sign in with a single-use emailed link (no password) and see only
 * the invoices, quotations, tickets and documents linked to the customers / contacts that carry their email address
 * in that organization. The portal identity is a separate session key; staff authentication is never consulted to
 * grant access and is never created here. Unknown slugs, disabled portals and organizations without the module: 404.
 */
final class PortalController extends Controller
{
    protected string $layout = 'layouts/portal';

    public const SENT_MESSAGE = 'If your email address is registered with us, you will receive a sign-in link shortly. It is valid for 30 minutes.';

    /** Resolve the organization and run $fn inside its tenant context. */
    private function inOrg(int|string $slug, callable $fn): Response
    {
        $org = Portal::resolveOrg((string) $slug);
        $orgId = (int) $org['id'];
        return Tenant::run($orgId, function () use ($fn, $org, $orgId) {
            $settings = Portal::settings($orgId);
            $response = $fn($org, $orgId, $settings);
            return $response->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Cache-Control', 'no-store');
        });
    }

    private function page(string $template, array $org, array $settings, array $data = []): Response
    {
        return $this->view($template, $data + ['org' => $org, 'portal' => $settings, 'slug' => $org['slug'], 'identity' => $data['identity'] ?? null]);
    }

    private function login(array $org): Response
    {
        return Response::redirect(Portal::url($org['slug']));
    }

    // ------------------------------------------------------------------ sign in

    public function show(Request $request, int|string $slug): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) {
            if (Portal::identity($orgId)) {
                return Response::redirect(Portal::url($org['slug'], '/home'));
            }
            return $this->page('portal/login', $org, $settings, ['title' => 'Sign in']);
        });
    }

    public function sendLink(Request $request, int|string $slug): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) use ($request) {
            $back = Portal::url($org['slug']);
            try {
                $data = Validator::validate($request->all(), ['email' => 'required|email|max:190'], ['email' => 'Email address']);
            } catch (ValidationException $e) {
                $errors = $e->errors;
                return $this->redirect($back, (string) reset($errors), 'error');
            }
            if (!RateLimiter::attempt(Portal::ipKey($request->ip()), Portal::IP_MAX, Portal::WINDOW)) {
                return $this->redirect($back, 'Too many sign-in requests. Please wait a few minutes and try again.', 'error');
            }
            $email = Portal::normalizeEmail($data['email']);
            // The per-address limit is silent: the answer must not differ between known and unknown addresses.
            if (RateLimiter::attempt(Portal::emailKey($orgId, $email), Portal::EMAIL_MAX, Portal::WINDOW)) {
                $match = Portal::match($orgId, $email);
                if (Portal::hasMatch($match)) {
                    $token = Portal::issueToken($orgId, $email, $request->ip());
                    $this->mailLink($org, $email, $match['name'], $token);
                    Portal::audit($orgId, 'portal.link_sent', null, null, 'Portal sign-in link sent to ' . $email, $email);
                }
            }
            return $this->redirect($back, self::SENT_MESSAGE);
        });
    }

    private function mailLink(array $org, string $email, string $name, string $token): void
    {
        $brand = $org['custom_crm_name'] ?: $org['name'];
        $link = url(Portal::url($org['slug'], '/auth/' . $token));
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $org['primary_color']) ? $org['primary_color'] : '#151618';
        $html = '<p>Hi' . ($name !== '' ? ' ' . e($name) : '') . ',</p>'
            . '<p>Use the button below to sign in to the ' . e($brand) . ' client portal. The link is valid for 30 minutes and can be used once.</p>'
            . '<p><a href="' . e($link) . '" style="display:inline-block;padding:10px 18px;background:' . e($color) . ';color:#fff;border-radius:999px;text-decoration:none">Open client portal</a></p>'
            . '<p style="color:#64748b;font-size:13px">Or paste this address into your browser:<br>' . e($link) . '</p>'
            . '<p style="color:#64748b;font-size:13px">If you did not request this, you can ignore this email.</p>';
        // Sent after the response is flushed, so the response time does not reveal whether the address is known.
        \App\Core\Deferred::add(function () use ($email, $brand, $html, $org) {
            Mailer::send($email, 'Your sign-in link for ' . $brand, $html, ['organization_id' => (int) $org['id']]);
        });
    }

    /** GET of the emailed link: only shows a "Continue" button (link scanners must not consume the token). */
    public function confirm(Request $request, int|string $slug, int|string $token): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) use ($token) {
            return $this->page('portal/continue', $org, $settings, ['title' => 'Sign in', 'token' => (string) $token]);
        });
    }

    public function auth(Request $request, int|string $slug, int|string $token): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId) use ($token) {
            $email = Portal::consumeToken($orgId, (string) $token);
            $match = $email !== null ? Portal::match($orgId, $email) : null;
            if ($email === null || !Portal::hasMatch($match)) {
                return $this->redirect(Portal::url($org['slug']), 'This sign-in link is invalid, has expired or was already used. Please request a new one.', 'error');
            }
            Portal::login($orgId, $email, $match);
            Portal::audit($orgId, 'portal.login', null, null, 'Client ' . $email . ' signed in to the portal', $email);
            return Response::redirect(Portal::url($org['slug'], '/home'));
        });
    }

    public function logout(Request $request, int|string $slug): Response
    {
        return $this->inOrg($slug, function (array $org) {
            Portal::logout();
            return $this->redirect(Portal::url($org['slug']), 'You have been signed out.');
        });
    }

    // ------------------------------------------------------------------ signed-in pages

    public function home(Request $request, int|string $slug): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) {
            $id = Portal::identity($orgId);
            if (!$id) {
                return $this->login($org);
            }
            $sections = Portal::activeSections($orgId, $settings);
            $data = ['invoices' => [], 'quotes' => [], 'tickets' => [], 'documents' => []];
            if (in_array('invoices', $sections, true)) {
                $data['invoices'] = Portal::salesDocs($orgId, $id, 'invoice');
            }
            if (in_array('quotes', $sections, true)) {
                $data['quotes'] = Portal::salesDocs($orgId, $id, 'quote');
            }
            if (in_array('tickets', $sections, true)) {
                $data['tickets'] = Portal::tickets($orgId, $id);
            }
            if (in_array('documents', $sections, true)) {
                $data['documents'] = Portal::documents($orgId, $id);
            }
            return $this->page('portal/home', $org, $settings, $data + [
                'title' => 'Home', 'identity' => $id, 'sections' => $sections,
                'canCreateTicket' => in_array('tickets', $sections, true) && $settings['allow_new_tickets'],
            ]);
        });
    }

    /** Guard for ticket pages: signed in, tickets section active. Returns [identity, settings] or a redirect. */
    private function ticketAccess(array $org, int $orgId, array $settings): array|Response
    {
        $id = Portal::identity($orgId);
        if (!$id) {
            return $this->login($org);
        }
        if (!in_array('tickets', Portal::activeSections($orgId, $settings), true)) {
            throw new HttpException(404, 'Page not found.');
        }
        return $id;
    }

    public function ticket(Request $request, int|string $slug, int|string $ticketId): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) use ($ticketId) {
            $id = $this->ticketAccess($org, $orgId, $settings);
            if ($id instanceof Response) {
                return $id;
            }
            $t = Portal::ticket($orgId, $id, (int) $ticketId);
            if (!$t) {
                throw new HttpException(404, 'Ticket not found.');
            }
            return $this->page('portal/ticket', $org, $settings, [
                'title' => $t['number'] . ' · ' . $t['subject'], 'identity' => $id, 'ticket' => $t,
                'thread' => Portal::ticketThread($orgId, (int) $t['id']), 'sections' => Portal::activeSections($orgId, $settings),
            ]);
        });
    }

    public function reply(Request $request, int|string $slug, int|string $ticketId): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) use ($request, $ticketId) {
            $id = $this->ticketAccess($org, $orgId, $settings);
            if ($id instanceof Response) {
                return $id;
            }
            $t = Portal::ticket($orgId, $id, (int) $ticketId);
            if (!$t) {
                throw new HttpException(404, 'Ticket not found.');
            }
            $back = Portal::url($org['slug'], '/tickets/' . $t['id']);
            if ($t['status'] === 'closed') {
                return $this->redirect($back, 'This ticket is closed. Please open a new ticket if you need more help.', 'error');
            }
            try {
                $v = Validator::validate($request->all(), ['body' => 'required|max:20000'], ['body' => 'Message']);
            } catch (ValidationException $e) {
                $errors = $e->errors;
                return $this->redirect($back, (string) reset($errors), 'error');
            }
            $now = DB::now();
            $changes = ['updated_at' => $now];
            // A client answer puts a ticket waiting for them (or already resolved) back in the agents' queue.
            if (in_array($t['status'], ['pending', 'resolved'], true)) {
                $changes += Helpdesk::statusChanges($t, 'open');
            }
            DB::transaction(function () use ($orgId, $t, $v, $now, $changes) {
                DB::insert('ticket_replies', [
                    'organization_id' => $orgId, 'ticket_id' => (int) $t['id'], 'user_id' => null,
                    'body' => $v['body'], 'is_internal' => 0, 'created_at' => $now,
                ]);
                Ticket::update((int) $t['id'], $changes);
            });
            if (isset($changes['status'])) {
                Portal::audit($orgId, 'ticket.status_changed', 'ticket', (int) $t['id'], 'Status changed from ' . Helpdesk::STATUSES[$t['status']][0] . ' to Open (client replied in the portal)', $id['email']);
            }
            $title = 'Client replied on ' . $t['number'];
            $body = ($id['name'] ?: $id['email']) . ': ' . str_limit($v['body'], 200);
            if ($t['assigned_to']) {
                Notifier::notify((int) $t['assigned_to'], 'ticket.reply', $title, $body, '/tickets/' . $t['id']);
            } else {
                Notifier::notifyAdmins('ticket.reply', $title, $body, '/tickets/' . $t['id']);
            }
            return $this->redirect($back, 'Your reply has been sent.');
        });
    }

    public function storeTicket(Request $request, int|string $slug): Response
    {
        return $this->inOrg($slug, function (array $org, int $orgId, array $settings) use ($request) {
            $id = $this->ticketAccess($org, $orgId, $settings);
            if ($id instanceof Response) {
                return $id;
            }
            $home = Portal::url($org['slug'], '/home');
            if (!$settings['allow_new_tickets']) {
                throw new HttpException(404, 'Page not found.');
            }
            try {
                $v = Validator::validate($request->all(), ['subject' => 'required|max:190', 'description' => 'required|max:20000'], ['description' => 'Message']);
            } catch (ValidationException $e) {
                $errors = $e->errors;
                return $this->redirect($home . '#new-ticket', (string) reset($errors), 'error');
            }
            $priority = 'medium';
            $data = [
                'subject' => $v['subject'], 'description' => $v['description'],
                'customer_id' => $id['customer_ids'][0] ?? null, 'contact_id' => $id['contact_ids'][0] ?? null,
                'company_id' => $id['company_id'] ?? null,
                'requester_name' => $id['name'] !== '' ? mb_substr((string) $id['name'], 0, 190) : null,
                'requester_email' => mb_substr((string) $id['email'], 0, 190),
                'priority' => $priority, 'status' => 'open', 'channel' => 'web',
                'assigned_to' => null, 'team_id' => null, 'due_at' => Helpdesk::dueAt($priority), 'created_by' => null,
            ];
            [$ticketId, $number] = DB::transaction(function () use ($data) {
                $number = Helpdesk::nextNumber();
                return [Ticket::create($data + ['number' => $number]), $number];
            });
            Portal::audit($orgId, 'ticket.created', 'ticket', $ticketId, "Client opened ticket $number in the portal: " . $data['subject'], $id['email']);
            Notifier::notifyAdmins('ticket.created', "New portal ticket $number", ($id['name'] ?: $id['email']) . ': ' . $data['subject'], '/tickets/' . $ticketId);
            return $this->redirect(Portal::url($org['slug'], '/tickets/' . $ticketId), "Ticket $number has been created. We will get back to you soon.");
        });
    }
}
