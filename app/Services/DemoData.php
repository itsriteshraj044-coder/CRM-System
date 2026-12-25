<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Tenant;

/**
 * Builds a realistic, self-contained demo workspace: a new organization (industry profile: real estate or tours &
 * travel, see PROFILES) with a sales
 * team and ~3 months of history (companies, contacts, leads incl. Meta ads leads, deals, customers, tasks,
 * notes, activities). Optional modules (quotes/invoices, helpdesk, targets) are filled when their tables exist.
 * Data goes into a NEW organization only, never into a real customer's workspace.
 */
final class DemoData
{
    private const FIRST = ['Aarav', 'Vivaan', 'Aditya', 'Vihaan', 'Arjun', 'Sai', 'Reyansh', 'Krishna', 'Ishaan', 'Rohan', 'Ananya', 'Diya', 'Saanvi', 'Aadhya', 'Pari', 'Myra', 'Anika', 'Kavya', 'Riya', 'Neha', 'Priya', 'Rahul', 'Vikram', 'Sneha', 'Pooja', 'Karan', 'Meera', 'Nikhil', 'Tanvi', 'Siddharth'];
    private const LAST = ['Sharma', 'Verma', 'Gupta', 'Mehta', 'Iyer', 'Reddy', 'Nair', 'Kapoor', 'Singh', 'Patel', 'Joshi', 'Malhotra', 'Bansal', 'Chopra', 'Desai', 'Kulkarni', 'Agarwal', 'Bose', 'Rao', 'Khanna'];
    private const CITIES = ['Mumbai', 'Pune', 'Bengaluru', 'Delhi', 'Gurugram', 'Noida', 'Hyderabad', 'Chennai', 'Ahmedabad', 'Kolkata'];
    private const INDUSTRIES = ['Construction', 'Finance', 'Real Estate', 'Logistics', 'Food & Beverage', 'Technology', 'Media', 'Retail', 'Healthcare', 'Textiles'];

    /** Industry profiles: everything that makes the sample data feel native to the business. */
    public const PROFILES = [
        'real-estate' => [
            'label' => 'Real Estate', 'template' => 'real-estate', 'org' => 'Skyline Realty (Demo)',
            'companies' => ['Apex Infra', 'BlueStone Ventures', 'Crescent Holdings', 'Delta Logistics', 'Evergreen Foods', 'Falcon Tech', 'Greenfield Developers', 'Horizon Media', 'Indus Capital', 'Jupiter Retail', 'Kaveri Textiles', 'Lotus Healthcare'],
            'campaigns' => ['Diwali Mega Launch', 'Sea View 3BHK', 'Weekend Site Visit', 'Luxury Villas Q4', 'First Home Offer'],
            'adsets' => ['Mumbai 25-45', 'Pune Investors', 'NRI Gulf'],
            'products' => [['2BHK Apartment', 6500000], ['3BHK Apartment', 9800000], ['Luxury Villa', 24000000], ['Commercial Office', 15000000]],
            'value_factor' => 1.0,
            'notes' => ['Called, interested in a site visit this weekend.', 'Shared brochure and price sheet on WhatsApp.', 'Asked for home-loan options, connecting with our finance partner.', 'Wants a 2nd visit with family.', 'Budget confirmed, negotiating on parking.'],
            'lost' => ['Budget too low', 'Bought elsewhere', 'Not reachable', 'Location mismatch'],
            'won_suffix' => 'Booking',
            'tasks' => [['call', 'Call back about site visit'], ['meeting', 'Site visit with family'], ['email', 'Send price sheet & floor plans'], ['follow_up', 'Follow up on home-loan documents'], ['whatsapp', 'Share location pin and brochure'], ['todo', 'Prepare booking agreement']],
            'tickets' => [['Possession date update needed', 'high', 'Possession'], ['Payment receipt not received', 'medium', 'Billing'], ['Request to change unit floor', 'low', 'Booking'], ['Water leakage in master bathroom', 'urgent', 'Maintenance'], ['Home loan NOC from builder', 'high', 'Documents'], ['Parking slot allotment', 'medium', 'Booking'], ['Club house membership query', 'low', 'General'], ['Wrong name on agreement draft', 'high', 'Documents']],
            'ticket_note' => 'Checked with the site team, ETA 2 working days.',
            'lines' => [['%s – booking amount', 0.1], ['Registration & legal charges', [25000, 60000]], ['Club house membership', 150000]],
            'thanks' => 'Thank you for choosing Skyline Realty.',
            'revenue_target' => [15000000, 40000000],
            'custom' => null,
        ],
        'travel' => [
            'label' => 'Tours & Travel', 'template' => 'travel', 'org' => 'Wanderlust Holidays (Demo)',
            'companies' => ['Infosys Travel Desk', 'Tata Consultancy Events', 'Reliance Retail HR', 'Mahindra Group Admin', 'HDFC Bank Rewards', 'Wipro Offsites', 'Zomato People Team', 'Byju\'s Incentives', 'Asian Paints Dealers Club', 'Larsen & Toubro MICE', 'Swiggy Culture Team', 'Godrej Properties CP Club'],
            'campaigns' => ['Bali Honeymoon Special', 'Kashmir Summer Escape', 'Dubai Shopping Festival', 'Kerala Backwaters Getaway', 'Europe 12 Nights Group Tour'],
            'adsets' => ['Couples 24-35', 'Families Metro Cities', 'Corporate HR Managers'],
            'products' => [['Domestic Holiday Package', 45000], ['International Holiday Package', 145000], ['Flight Booking', 12000], ['Hotel Booking', 18000], ['Visa Assistance', 6500]],
            'prices' => ['Domestic Holiday Package' => 45000, 'International Holiday Package' => 145000, 'Flight Booking' => 12000, 'Hotel Booking' => 18000, 'Visa Assistance' => 6500],
            'value_factor' => 2.5,
            'notes' => ['Shared 3 itinerary options on WhatsApp, client prefers the 5N/6D plan.', 'Wants a sea-facing room and airport transfers included.', 'Asked about visa timelines and travel insurance.', 'Travelling with 2 kids, needs a family suite.', 'Comparing with another agency, offered free candle-light dinner.'],
            'lost' => ['Booked with another agency', 'Trip postponed', 'Budget too low', 'Visa rejected'],
            'won_suffix' => 'Trip booking',
            'tasks' => [['call', 'Call to finalise travel dates'], ['email', 'Send day-wise itinerary PDF'], ['whatsapp', 'Share hotel options and photos'], ['follow_up', 'Collect passport copies for visa'], ['todo', 'Book flights and confirm PNR'], ['meeting', 'Pre-departure briefing call']],
            'tickets' => [['Flight rescheduled by airline', 'urgent', 'Flights'], ['Need hotel room upgrade', 'medium', 'Hotels'], ['Visa documents checklist', 'high', 'Visa'], ['Refund for cancelled activity', 'high', 'Refunds'], ['Change pickup time for airport transfer', 'medium', 'Transfers'], ['Add one more traveller', 'low', 'Booking'], ['Travel insurance certificate', 'medium', 'Documents'], ['Vegetarian meals on the flight', 'low', 'Flights']],
            'ticket_note' => 'Spoke to the ground handler, confirmation expected by tonight.',
            'lines' => [['%s (per person)', 'pp'], ['Return flights (economy)', [18000, 42000]], ['Travel insurance', 1499]],
            'thanks' => 'Thank you for travelling with Wanderlust Holidays. Have a wonderful trip!',
            'revenue_target' => [800000, 2500000],
            'custom' => 'travel',
        ],
    ];

    /** Active profile while seeding. */
    private static array $p = [];

    /**
     * Creates the demo organization and fills it.
     * @return array{organization_id:int, admin_email:string, password:string, counts:array}
     */
    public static function createWorkspace(?string $name = null, string $industry = 'real-estate'): array
    {
        mt_srand(random_int(1, PHP_INT_MAX));
        self::$p = self::PROFILES[$industry] ?? self::PROFILES['real-estate'];
        $planId = (int) DB::value("SELECT id FROM plans WHERE is_active = 1 ORDER BY (slug = 'business') DESC, price_monthly DESC LIMIT 1") ?: null;
        $tplId = (int) DB::value("SELECT id FROM industry_templates WHERE slug = ? LIMIT 1", [self::$p['template']]) ?: null;
        $suffix = strtolower(bin2hex(random_bytes(3)));
        $password = 'Demo-' . bin2hex(random_bytes(4)) . '!';
        $email = "demo-$suffix@demo.example.com";
        $res = OrgProvisioner::create([
            'name' => $name ?: self::$p['org'], 'slug' => 'demo-' . $suffix, 'plan_id' => $planId, 'industry_template_id' => $tplId,
            'admin_name' => 'Demo Owner', 'admin_email' => $email, 'admin_password' => $password,
            'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'country' => 'India', 'email' => $email,
        ]);
        $orgId = (int) $res['organization_id'];
        $counts = Tenant::run($orgId, fn () => DB::transaction(fn () => self::seed($orgId, (int) $res['admin_user_id'], $password, $suffix)));
        return ['organization_id' => $orgId, 'admin_email' => $email, 'password' => $password, 'counts' => $counts];
    }

    /** Fills an (empty) organization with demo records. */
    public static function seed(int $orgId, int $adminId, string $password, string $suffix): array
    {
        self::$p = self::$p ?: self::PROFILES['real-estate'];
        $now = time();
        $ts = fn (int $t) => gmdate('Y-m-d H:i:s', $t);
        $pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];
        $person = fn () => [$pick(self::FIRST), $pick(self::LAST)];
        $phone = fn () => '+91 9' . mt_rand(100000000, 999999999);
        $c = ['users' => 0, 'companies' => 0, 'contacts' => 0, 'leads' => 0, 'deals' => 0, 'customers' => 0, 'tasks' => 0, 'notes' => 0];

        // --- team ---
        $role = fn (string $slug) => (int) DB::value('SELECT id FROM roles WHERE organization_id = ? AND slug = ?', [$orgId, $slug]);
        $teamId = DB::insert('teams', ['organization_id' => $orgId, 'name' => 'Sales Team', 'created_at' => $ts($now), 'updated_at' => $ts($now)]);
        $users = [$adminId];
        foreach ([['Meera Kapoor', 'sales-manager'], ['Rohan Verma', 'sales-executive'], ['Ananya Iyer', 'sales-executive'], ['Karan Malhotra', 'sales-executive'], ['Sneha Rao', 'support-executive']] as $i => [$n, $slug]) {
            $users[] = DB::insert('users', [
                'organization_id' => $orgId, 'role_id' => $role($slug) ?: $role('sales-executive'), 'team_id' => $slug === 'support-executive' ? null : $teamId,
                'name' => $n, 'email' => strtolower(explode(' ', $n)[0]) . "-$suffix@demo.example.com", 'password' => password_hash($password, PASSWORD_DEFAULT),
                'job_title' => ['sales-manager' => 'Sales Manager', 'sales-executive' => 'Sales Executive', 'support-executive' => 'Support Executive'][$slug],
                'phone' => $phone(), 'status' => 'active', 'calendar_token' => Crypto::randomToken(24), 'created_at' => $ts($now - 100 * 86400), 'updated_at' => $ts($now),
            ]);
            $c['users']++;
        }
        DB::update('teams', ['manager_user_id' => $users[1]], ['id' => $teamId]);
        $sales = array_slice($users, 0, 5);

        // --- reference data from the template ---
        $statuses = DB::select('SELECT id, is_won, is_lost FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$orgId]);
        $sources = DB::select('SELECT id, slug FROM lead_sources WHERE organization_id = ? ORDER BY sort_order', [$orgId]);
        $products = DB::select('SELECT id, price, name FROM products WHERE organization_id = ? ORDER BY id', [$orgId]);
        foreach (self::$p['prices'] ?? [] as $pn => $pp) { // template products come without prices
            DB::query('UPDATE products SET price = ? WHERE organization_id = ? AND name = ? AND price IS NULL', [$pp, $orgId, $pn]);
        }
        $products = DB::select('SELECT id, price, name FROM products WHERE organization_id = ? ORDER BY id', [$orgId]);
        if (!$products) {
            foreach (self::$p['products'] as [$pn, $pp]) {
                DB::insert('products', ['organization_id' => $orgId, 'name' => $pn, 'price' => $pp, 'is_active' => 1, 'created_at' => $ts($now), 'updated_at' => $ts($now)]);
            }
            $products = DB::select('SELECT id, price, name FROM products WHERE organization_id = ? ORDER BY id', [$orgId]);
        }
        $pipelineId = (int) DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY is_default DESC, sort_order LIMIT 1', [$orgId]);
        $stages = DB::select('SELECT id, probability, is_won, is_lost FROM pipeline_stages WHERE pipeline_id = ? ORDER BY sort_order', [$pipelineId]);
        $openStatuses = array_values(array_filter($statuses, fn ($s) => !$s['is_won'] && !$s['is_lost']));
        $wonStatus = current(array_filter($statuses, fn ($s) => $s['is_won'])) ?: null;
        $lostStatus = current(array_filter($statuses, fn ($s) => $s['is_lost'])) ?: null;
        $metaSources = array_values(array_filter($sources, fn ($s) => in_array($s['slug'], ['facebook-ads', 'instagram-ads'], true)));

        // --- companies & contacts ---
        $companies = [];
        foreach (self::$p['companies'] as $i => $cn) {
            $companies[] = DB::insert('companies', [
                'organization_id' => $orgId, 'name' => $cn, 'industry' => self::INDUSTRIES[$i % count(self::INDUSTRIES)],
                'website' => 'https://' . strtolower(str_replace(' ', '', $cn)) . '.example.com', 'phone' => $phone(),
                'city' => $pick(self::CITIES), 'country' => 'India', 'employees' => mt_rand(20, 2000), 'annual_revenue' => mt_rand(5, 500) * 1000000,
                'owner_id' => $pick($sales), 'created_by' => $adminId, 'created_at' => $ts($now - mt_rand(40, 100) * 86400), 'updated_at' => $ts($now),
            ]);
            $c['companies']++;
        }
        $contacts = [];
        for ($i = 0; $i < 30; $i++) {
            [$f, $l] = $person();
            $contacts[] = DB::insert('contacts', [
                'organization_id' => $orgId, 'company_id' => $i < 24 ? $companies[$i % count($companies)] : null, 'first_name' => $f, 'last_name' => $l,
                'email' => strtolower("$f.$l$i@example.com"), 'phone' => $phone(), 'job_title' => $pick(['Director', 'Founder', 'Purchase Head', 'CFO', 'Manager', 'Owner']),
                'city' => $pick(self::CITIES), 'country' => 'India', 'owner_id' => $pick($sales), 'consent_marketing' => mt_rand(0, 1),
                'created_by' => $adminId, 'created_at' => $ts($now - mt_rand(5, 95) * 86400), 'updated_at' => $ts($now),
            ]);
            $c['contacts']++;
        }

        // --- leads (90 days, more recent = more leads) ---
        $leads = [];
        for ($i = 0; $i < 140; $i++) {
            [$f, $l] = $person();
            $age = (int) floor(90 * (mt_rand(0, 1000) / 1000) ** 1.6);
            $created = $now - $age * 86400 - mt_rand(0, 80000);
            $isMeta = $metaSources && mt_rand(1, 100) <= 45;
            $source = $isMeta ? $pick($metaSources) : ($sources ? $pick($sources) : null);
            $roll = mt_rand(1, 100);
            $status = $roll <= 18 && $wonStatus ? $wonStatus : ($roll <= 28 && $lostStatus ? $lostStatus : ($openStatuses ? $pick($openStatuses) : null));
            $product = $pick($products);
            $owner = mt_rand(1, 100) <= 92 ? $pick($sales) : null;
            $contacted = $age > 0 && mt_rand(1, 100) <= 80 ? $created + mt_rand(600, 2 * 86400) : null;
            $lead = [
                'organization_id' => $orgId, 'first_name' => $f, 'last_name' => $l, 'full_name' => "$f $l",
                'email' => strtolower("$f.$l.$i@example.com"), 'phone' => $phone(), 'city' => $pick(self::CITIES), 'country' => 'India',
                'source_id' => $source['id'] ?? null, 'status_id' => $status['id'] ?? null, 'product_id' => $product['id'], 'owner_id' => $owner,
                'team_id' => $owner && $owner !== $adminId ? $teamId : null, 'priority' => $pick(['low', 'medium', 'medium', 'high', 'urgent']),
                'score' => mt_rand(8, 96), 'value' => round((float) $product['price'] * self::$p['value_factor'] * mt_rand(90, 110) / 100, -3), 'custom' => self::customFields(),
                'last_contacted_at' => $contacted ? $ts(min($contacted, $now)) : null, 'assigned_at' => $owner ? $ts($created + 60) : null,
                'next_follow_up_at' => $status && !$status['is_won'] && !$status['is_lost'] && mt_rand(1, 100) <= 45 ? $ts($now + mt_rand(-2, 6) * 86400 + mt_rand(0, 30000)) : null,
                'lost_reason' => $status && $status['is_lost'] ? $pick(self::$p['lost']) : null,
                'consent_marketing' => 1, 'consent_at' => $ts($created), 'consent_source' => $isMeta ? 'Meta Lead Ads form' : 'Website form',
                'created_by' => $isMeta ? null : $adminId, 'created_at' => $ts($created), 'updated_at' => $ts($created),
            ];
            if ($isMeta) {
                $camp = $pick(self::$p['campaigns']);
                $lead += [
                    'meta_lead_id' => 'demo' . $suffix . $i, 'meta_platform' => ($source['slug'] ?? '') === 'instagram-ads' ? 'ig' : 'fb',
                    'meta_campaign_name' => $camp, 'meta_campaign_id' => (string) crc32($camp), 'meta_ad_name' => $camp . ' – Ad ' . mt_rand(1, 3),
                    'meta_adset_name' => $pick(self::$p['adsets']), 'meta_created_time' => $ts($created),
                    'utm_source' => 'facebook', 'utm_medium' => 'paid_social', 'utm_campaign' => $camp,
                ];
            }
            $id = DB::insert('leads', $lead);
            $leads[] = ['id' => $id, 'won' => (bool) ($status['is_won'] ?? false), 'owner' => $owner, 'created' => $created, 'name' => "$f $l", 'email' => $lead['email'], 'phone' => $lead['phone'], 'value' => $lead['value'], 'product' => $product['id']];
            $c['leads']++;
            Activity::log('lead', $id, 'created', $isMeta ? 'Lead received from ' . ($lead['meta_platform'] === 'ig' ? 'Instagram' : 'Facebook') . ' ad' : 'Lead created');
            if ($contacted && $contacted < $now) {
                $note = $pick(self::$p['notes']);
                DB::insert('notes', ['organization_id' => $orgId, 'user_id' => $owner ?? $adminId, 'notable_type' => 'lead', 'notable_id' => $id, 'body' => $note, 'created_at' => $ts($contacted), 'updated_at' => $ts($contacted)]);
                DB::insert('activities', ['organization_id' => $orgId, 'user_id' => $owner ?? $adminId, 'subject_type' => 'lead', 'subject_id' => $id, 'type' => $pick(['call', 'whatsapp', 'email']), 'title' => 'Follow-up', 'body' => $note, 'created_at' => $ts($contacted)]);
                $c['notes']++;
            }
        }
        // fix activity timestamps written "now" by Activity::log to the lead's creation time
        DB::query("UPDATE activities a JOIN leads l ON l.id = a.subject_id AND a.subject_type = 'lead' SET a.created_at = l.created_at WHERE a.organization_id = ? AND a.type = 'created'", [$orgId]);

        // --- converted leads -> customers ---
        $customers = [];
        foreach (array_filter($leads, fn ($l) => $l['won']) as $l) {
            $since = $l['created'] + mt_rand(3, 20) * 86400;
            $since = min($since, $now);
            $cid = DB::insert('customers', [
                'organization_id' => $orgId, 'type' => 'individual', 'name' => $l['name'], 'email' => $l['email'], 'phone' => $l['phone'],
                'status' => 'active', 'lifetime_value' => $l['value'], 'customer_since' => gmdate('Y-m-d', $since), 'owner_id' => $l['owner'],
                'lead_id' => $l['id'], 'created_by' => $adminId, 'created_at' => $ts($since), 'updated_at' => $ts($since),
            ]);
            DB::update('leads', ['customer_id' => $cid, 'converted_at' => $ts($since)], ['id' => $l['id']]);
            $customers[] = ['id' => $cid, 'lead' => $l, 'since' => $since];
            $c['customers']++;
        }

        // --- deals ---
        $openStages = array_values(array_filter($stages, fn ($s) => !$s['is_won'] && !$s['is_lost']));
        $wonStage = current(array_filter($stages, fn ($s) => $s['is_won'])) ?: null;
        $lostStage = current(array_filter($stages, fn ($s) => $s['is_lost'])) ?: null;
        $deals = [];
        foreach ($customers as $cu) { // won deals for every customer
            if (!$wonStage) {
                break;
            }
            $deals[] = DB::insert('deals', [
                'organization_id' => $orgId, 'pipeline_id' => $pipelineId, 'stage_id' => $wonStage['id'], 'title' => $cu['lead']['name'] . ' – ' . self::$p['won_suffix'],
                'value' => $cu['lead']['value'], 'currency' => 'INR', 'probability' => 100, 'status' => 'won', 'owner_id' => $cu['lead']['owner'],
                'lead_id' => $cu['lead']['id'], 'customer_id' => $cu['id'], 'product_id' => $cu['lead']['product'], 'won_at' => $ts($cu['since']),
                'expected_close_date' => gmdate('Y-m-d', $cu['since']), 'created_by' => $adminId, 'created_at' => $ts($cu['lead']['created']), 'updated_at' => $ts($cu['since']),
            ]);
        }
        for ($i = 0; $i < 22 && $openStages; $i++) { // open pipeline + a few lost
            $lost = $lostStage && $i % 7 === 6;
            $stage = $lost ? $lostStage : $openStages[$i % count($openStages)];
            $product = $pick($products);
            $created = $now - mt_rand(2, 70) * 86400;
            $deals[] = DB::insert('deals', [
                'organization_id' => $orgId, 'pipeline_id' => $pipelineId, 'stage_id' => $stage['id'],
                'title' => self::$p['companies'][$i % count(self::$p['companies'])] . ' – ' . $product['name'], 'value' => round((float) $product['price'] * mt_rand(80, 140) / 100, -3),
                'currency' => 'INR', 'probability' => (int) $stage['probability'], 'status' => $lost ? 'lost' : 'open', 'owner_id' => $pick($sales),
                'contact_id' => $contacts[$i % count($contacts)], 'company_id' => $companies[$i % count($companies)], 'product_id' => $product['id'],
                'expected_close_date' => gmdate('Y-m-d', $now + mt_rand(5, 60) * 86400), 'lost_at' => $lost ? $ts($now - mt_rand(1, 20) * 86400) : null,
                'lost_reason' => $lost ? $pick(self::$p['lost']) : null, 'position' => $i, 'created_by' => $adminId, 'created_at' => $ts($created), 'updated_at' => $ts($created),
            ]);
        }
        $c['deals'] = count($deals);

        // --- tasks ---
        $titles = self::$p['tasks'];
        for ($i = 0; $i < 36; $i++) {
            [$type, $title] = $pick($titles);
            $l = $pick($leads);
            $due = $now + mt_rand(-5, 10) * 86400 + mt_rand(-20000, 20000);
            $done = $due < $now && mt_rand(1, 100) <= 70;
            DB::insert('tasks', [
                'organization_id' => $orgId, 'title' => $title . ' – ' . $l['name'], 'type' => $type, 'priority' => $pick(['low', 'medium', 'high', 'urgent']),
                'status' => $done ? 'completed' : ($due > $now && mt_rand(1, 100) <= 20 ? 'in_progress' : 'pending'), 'due_at' => $ts($due),
                'assigned_to' => $l['owner'] ?? $pick($sales), 'created_by' => $adminId, 'related_type' => 'lead', 'related_id' => $l['id'],
                'completed_at' => $done ? $ts($due + 3600) : null, 'created_at' => $ts($due - 3 * 86400), 'updated_at' => $ts($now),
            ]);
            $c['tasks']++;
        }

        $c += self::seedOptionalModules($orgId, $adminId, $sales, $customers, $contacts, $products, $now);
        return $c;
    }

    /** Fills feature modules that may not be installed yet (tables are checked first). */
    private static function seedOptionalModules(int $orgId, int $adminId, array $sales, array $customers, array $contacts, array $products, int $now): array
    {
        $out = [];
        $ts = fn (int $t) => gmdate('Y-m-d H:i:s', $t);
        $pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];

        if (self::tableExists('tickets') && $customers) {
            $agent = (int) DB::value("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.organization_id = ? AND r.slug = 'support-executive' LIMIT 1", [$orgId]) ?: $adminId;
            $subjects = self::$p['tickets'];
            $n = 0;
            for ($i = 0; $i < 18; $i++) {
                [$subject, $priority, $category] = $pick($subjects);
                $cu = $pick($customers);
                $created = $now - mt_rand(1, 40) * 86400 - mt_rand(0, 80000);
                $status = $pick(['open', 'open', 'pending', 'on_hold', 'resolved', 'resolved', 'closed']);
                $responded = $status !== 'open' || mt_rand(0, 1) ? $created + mt_rand(900, 6 * 3600) : null;
                $resolved = in_array($status, ['resolved', 'closed'], true) ? $created + mt_rand(1, 5) * 86400 : null;
                $tid = DB::insert('tickets', [
                    'organization_id' => $orgId, 'number' => Helpdesk::nextNumber(), 'subject' => $subject,
                    'description' => "Hi team,\n\n$subject. Please help at the earliest.\n\nThanks,\n" . $cu['lead']['name'],
                    'customer_id' => $cu['id'], 'requester_name' => $cu['lead']['name'], 'requester_email' => $cu['lead']['email'],
                    'priority' => $priority, 'status' => $status, 'category' => $category, 'channel' => $pick(['email', 'phone', 'whatsapp', 'web']),
                    'assigned_to' => mt_rand(1, 100) <= 85 ? $agent : null, 'due_at' => Helpdesk::dueAt($priority, $ts($created)),
                    'first_response_at' => $responded ? $ts(min($responded, $now)) : null, 'resolved_at' => $resolved ? $ts(min($resolved, $now)) : null,
                    'closed_at' => $status === 'closed' && $resolved ? $ts(min($resolved + 86400, $now)) : null,
                    'created_by' => $agent, 'created_at' => $ts($created), 'updated_at' => $ts($resolved ? min($resolved, $now) : $created),
                ]);
                if ($responded) {
                    DB::insert('ticket_replies', ['organization_id' => $orgId, 'ticket_id' => $tid, 'user_id' => $agent, 'body' => "Hello,\n\nThanks for reaching out. We are looking into this and will update you shortly.", 'is_internal' => 0, 'created_at' => $ts(min($responded, $now))]);
                    DB::insert('ticket_replies', ['organization_id' => $orgId, 'ticket_id' => $tid, 'user_id' => $agent, 'body' => self::$p['ticket_note'], 'is_internal' => 1, 'created_at' => $ts(min($responded + 1800, $now))]);
                }
                $n++;
            }
            $out['tickets'] = $n;
        }

        if (self::tableExists('sales_documents') && $customers) {
            $made = ['quotes' => 0, 'invoices' => 0];
            $plan = [
                ['quote', 'draft'], ['quote', 'sent'], ['quote', 'sent'], ['quote', 'accepted'], ['quote', 'declined'], ['quote', 'sent'],
                ['invoice', 'sent'], ['invoice', 'paid'], ['invoice', 'paid'], ['invoice', 'partially_paid'], ['invoice', 'sent'], ['invoice', 'paid'],
            ];
            foreach ($plan as $i => [$type, $status]) {
                $cu = $customers[$i % count($customers)];
                $product = $pick($products);
                $issued = $now - mt_rand(2, 50) * 86400;
                $pax = self::$p['custom'] === 'travel' ? mt_rand(2, 5) : 1;
                $lines = [];
                foreach (self::$p['lines'] as [$desc, $price]) {
                    $isProduct = str_contains($desc, '%s');
                    $unit = match (true) {
                        $price === 'pp' => (float) $product['price'],
                        is_float($price) => round((float) $product['price'] * $price, -3),
                        is_array($price) => round(mt_rand($price[0], $price[1]), -2),
                        default => (float) $price,
                    };
                    $lines[] = ['product_id' => $isProduct ? $product['id'] : null, 'description' => $isProduct ? sprintf($desc, $product['name']) : $desc,
                        'quantity' => $isProduct || self::$p['custom'] === 'travel' ? $pax : 1, 'unit_price' => $unit, 'discount_pct' => $isProduct ? $pick([0, 0, 2, 5]) : 0, 'tax_pct' => self::$p['custom'] === 'travel' ? 5 : 18];
                }
                $calc = SalesDocs::computeLines($lines);
                $t = $calc['totals'];
                $docId = DB::insert('sales_documents', [
                    'organization_id' => $orgId, 'type' => $type, 'number' => SalesDocs::nextNumber($type), 'status' => $status === 'partially_paid' || $status === 'paid' ? 'sent' : $status,
                    'customer_id' => $cu['id'], 'owner_id' => $cu['lead']['owner'] ?? $adminId, 'issue_date' => gmdate('Y-m-d', $issued),
                    'due_date' => $type === 'invoice' ? gmdate('Y-m-d', $issued + 14 * 86400) : null,
                    'valid_until' => $type === 'quote' ? gmdate('Y-m-d', $issued + 30 * 86400) : null, 'currency' => 'INR',
                    'subtotal' => $t['subtotal'], 'discount_total' => $t['discount_total'], 'tax_total' => $t['tax_total'], 'total' => $t['total'], 'amount_paid' => 0,
                    'notes' => self::$p['thanks'], 'terms' => SalesDocs::defaultTerms($type), 'public_token' => SalesDocs::token(),
                    'sent_at' => $status !== 'draft' ? $ts($issued + 3600) : null, 'accepted_at' => $status === 'accepted' ? $ts($issued + 3 * 86400) : null,
                    'declined_at' => $status === 'declined' ? $ts($issued + 4 * 86400) : null,
                    'created_by' => $adminId, 'created_at' => $ts($issued), 'updated_at' => $ts($issued),
                ]);
                SalesDocs::saveItems($docId, $calc['items']);
                if ($type === 'invoice' && in_array($status, ['paid', 'partially_paid'], true)) {
                    $amount = $status === 'paid' ? $t['total'] : round($t['total'] * 0.4, 2);
                    DB::insert('payments', ['organization_id' => $orgId, 'document_id' => $docId, 'amount' => $amount, 'paid_at' => gmdate('Y-m-d', min($issued + 5 * 86400, $now)), 'method' => $pick(['bank_transfer', 'upi', 'cheque']), 'reference' => 'TXN' . mt_rand(100000, 999999), 'created_by' => $adminId, 'created_at' => $ts(min($issued + 5 * 86400, $now))]);
                    SalesDocs::refreshPayments($docId);
                }
                $made[$type === 'quote' ? 'quotes' : 'invoices']++;
            }
            $out += $made;
        }

        if (self::tableExists('projects') && $customers) {
            $n = 0;
            $isTravel = self::$p['custom'] === 'travel';
            $phases = $isTravel
                ? [['Itinerary & bookings', ['Confirm flights and PNR', 'Block hotel rooms', 'Book sightseeing & transfers']], ['Documents', ['Collect passports', 'Apply for visas', 'Issue travel insurance']], ['Departure', ['Send final itinerary & vouchers', 'Pre-departure briefing call', 'Airport assistance']]]
                : [['Documentation', ['Collect KYC documents', 'Prepare sale agreement', 'Home-loan sanction letter']], ['Registration', ['Pay stamp duty', 'Registration appointment', 'Hand over registered copy']], ['Possession', ['Final unit inspection', 'Hand over keys', 'Welcome kit & society intro']]];
            foreach (array_slice($customers, 0, 5) as $k => $cu) {
                $start = $cu['since'];
                $pid = DB::insert('projects', [
                    'organization_id' => $orgId, 'code' => Projects::nextCode(), 'name' => $cu['lead']['name'] . ' – ' . ($isTravel ? 'Trip delivery' : 'Handover'),
                    'customer_id' => $cu['id'], 'owner_id' => $cu['lead']['owner'] ?? $adminId, 'status' => $k === 4 ? 'completed' : ($k === 3 ? 'planning' : 'active'),
                    'priority' => $pick(['medium', 'high']), 'start_date' => gmdate('Y-m-d', $start), 'due_date' => gmdate('Y-m-d', $start + 45 * 86400),
                    'completed_at' => $k === 4 ? $ts($now - 86400) : null, 'budget' => $cu['lead']['value'], 'currency' => 'INR',
                    'description' => 'Everything needed after the booking, tracked step by step.', 'created_by' => $adminId, 'created_at' => $ts($start), 'updated_at' => $ts($now),
                ]);
                $team = array_values(array_unique(array_filter([$cu['lead']['owner'] ?? $adminId, $adminId, $pick($sales)])));
                foreach ($team as $uid) {
                    DB::query('INSERT IGNORE INTO project_members (organization_id, project_id, user_id, created_at) VALUES (?, ?, ?, ?)', [$orgId, $pid, $uid, $ts($start)]);
                }
                $doneUntil = $k === 4 ? 99 : ($k === 3 ? 0 : mt_rand(2, 6));
                $i = 0;
                foreach ($phases as $mi => [$mName, $titles]) {
                    $mid = DB::insert('project_milestones', ['organization_id' => $orgId, 'project_id' => $pid, 'name' => $mName, 'due_date' => gmdate('Y-m-d', $start + ($mi + 1) * 15 * 86400), 'completed_at' => $doneUntil >= ($mi + 1) * 3 ? $ts($start + ($mi + 1) * 14 * 86400) : null, 'sort_order' => $mi, 'created_at' => $ts($start), 'updated_at' => $ts($start)]);
                    foreach ($titles as $title) {
                        $status = $i < $doneUntil ? 'done' : ($i === $doneUntil ? 'in_progress' : ($i === $doneUntil + 1 ? 'review' : 'todo'));
                        $assignee = $team[$i % count($team)];
                        $tid = DB::insert('project_tasks', [
                            'organization_id' => $orgId, 'project_id' => $pid, 'milestone_id' => $mid, 'title' => $title, 'assigned_to' => $assignee, 'status' => $status,
                            'priority' => $pick(['low', 'medium', 'high']), 'due_date' => gmdate('Y-m-d', $start + ($i + 2) * 4 * 86400), 'estimate_hours' => mt_rand(1, 6),
                            'completed_at' => $status === 'done' ? $ts(min($start + ($i + 1) * 4 * 86400, $now)) : null, 'sort_order' => $i, 'created_by' => $adminId,
                            'created_at' => $ts($start), 'updated_at' => $ts($now),
                        ]);
                        if ($status !== 'todo') {
                            DB::insert('project_time_logs', ['organization_id' => $orgId, 'project_id' => $pid, 'project_task_id' => $tid, 'user_id' => $assignee, 'minutes' => mt_rand(2, 10) * 15, 'note' => 'Worked on ' . strtolower($title), 'logged_on' => gmdate('Y-m-d', min($start + ($i + 1) * 4 * 86400, $now)), 'created_at' => $ts($now)]);
                        }
                        $i++;
                    }
                }
                $n++;
            }
            $out['projects'] = $n;
        }

        if (self::tableExists('documents') && $customers) {
            $n = 0;
            $tpls = [];
            foreach (Documents::STARTERS as [$tName, $tCat, $tBody]) {
                $tpls[] = ['id' => DB::insert('document_templates', ['organization_id' => $orgId, 'name' => $tName, 'category' => $tCat, 'body' => $tBody, 'created_by' => $adminId, 'created_at' => $ts($now), 'updated_at' => $ts($now)]), 'name' => $tName, 'body' => $tBody];
            }
            foreach (['signed', 'signed', 'sent', 'viewed', 'draft'] as $k => $status) {
                $cu = $customers[($k + 2) % count($customers)];
                $tpl = $tpls[$k % count($tpls)];
                $sent = $now - mt_rand(3, 25) * 86400;
                $body = Documents::merge($tpl['body'], ['client_name' => $cu['lead']['name'], 'client_email' => $cu['lead']['email'], 'company' => '', 'deal_title' => '', 'deal_value' => '', 'date' => gmdate('d M Y', $sent), 'org_name' => self::$p['org'], 'owner_name' => 'Demo Owner']);
                $signed = $status === 'signed';
                DB::insert('documents', [
                    'organization_id' => $orgId, 'number' => Documents::nextNumber(), 'title' => $tpl['name'] . ' – ' . $cu['lead']['name'], 'body' => $status === 'draft' ? $tpl['body'] : $body,
                    'template_id' => $tpl['id'], 'customer_id' => $cu['id'], 'owner_id' => $cu['lead']['owner'] ?? $adminId, 'status' => $status, 'public_token' => Documents::token(),
                    'signer_name' => $cu['lead']['name'], 'signer_email' => $cu['lead']['email'], 'sent_at' => $status !== 'draft' ? $ts($sent) : null,
                    'viewed_at' => in_array($status, ['viewed', 'signed'], true) ? $ts($sent + 3600) : null, 'signed_at' => $signed ? $ts($sent + 7200) : null,
                    'signature_name_typed' => $signed ? $cu['lead']['name'] : null, 'signature_method' => $signed ? 'type' : null, 'signer_ip' => $signed ? '103.21.58.' . mt_rand(2, 250) : null,
                    'signer_user_agent' => $signed ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)' : null, 'content_hash' => $status !== 'draft' ? Documents::hash($body) : null,
                    'expires_at' => $status !== 'draft' ? $ts($sent + 30 * 86400) : null, 'created_by' => $adminId, 'created_at' => $ts($sent - 3600), 'updated_at' => $ts($sent),
                ]);
                $n++;
            }
            $out['documents'] = $n;
        }

        if (self::tableExists('campaigns')) {
            $isTravel = self::$p['custom'] === 'travel';
            $body = $isTravel
                ? "Hi {{first_name}},\n\nOur festive holiday deals are live: Bali 5N from ₹42,999 and Dubai 4N from ₹38,999 per person, flights included.\n\nReply to this email and we will plan your trip.\n\nTeam {{org_name}}"
                : "Hi {{first_name}},\n\nBookings for our new tower are open with a festive offer: zero stamp duty and free modular kitchen.\n\nReply to book a site visit this weekend.\n\nTeam {{org_name}}";
            DB::insert('message_templates', ['organization_id' => $orgId, 'name' => 'Festive offer', 'channel' => 'email', 'subject' => 'A festive offer for you, {{first_name}}', 'body' => $body, 'created_by' => $adminId, 'created_at' => $ts($now - 20 * 86400), 'updated_at' => $ts($now - 20 * 86400)]);
            DB::insert('message_templates', ['organization_id' => $orgId, 'name' => 'Follow-up reminder', 'channel' => 'whatsapp', 'body' => 'Hi {{first_name}}, just checking in on your enquiry with {{org_name}}. Any questions? Reply here 🙂', 'created_by' => $adminId, 'created_at' => $ts($now - 20 * 86400), 'updated_at' => $ts($now - 20 * 86400)]);
            $sentAt = $now - 6 * 86400;
            DB::insert('campaigns', ['organization_id' => $orgId, 'name' => $isTravel ? 'Festive holiday deals' : 'Festive tower launch', 'channel' => 'email', 'subject' => 'A festive offer for you, {{first_name}}', 'body' => $body, 'audience' => json_encode(['entity' => 'leads']), 'status' => 'sent', 'started_at' => $ts($sentAt), 'finished_at' => $ts($sentAt + 900), 'total_recipients' => 112, 'sent_count' => 104, 'failed_count' => 2, 'skipped_count' => 6, 'created_by' => $adminId, 'created_at' => $ts($sentAt - 86400), 'updated_at' => $ts($sentAt + 900)]);
            DB::insert('campaigns', ['organization_id' => $orgId, 'name' => $isTravel ? 'Summer early-bird (draft)' : 'Weekend site visit invite (draft)', 'channel' => 'email', 'subject' => 'Plan ahead with {{org_name}}', 'body' => $body, 'audience' => json_encode(['entity' => 'leads']), 'status' => 'draft', 'created_by' => $adminId, 'created_at' => $ts($now - 86400), 'updated_at' => $ts($now - 86400)]);
            $out['campaigns'] = 2;
        }

        if (self::tableExists('inbox_threads') && $customers) {
            $n = 0;
            foreach (array_slice($customers, 0, 6) as $k => $cu) {
                $t = $now - (6 - $k) * 3 * 3600;
                $digits = preg_replace('/\D+/', '', $cu['lead']['phone']);
                $msgs = [
                    ['outbound', 'Hi ' . explode(' ', $cu['lead']['name'])[0] . ', thanks for booking with us! Sharing the next steps shortly.', $t - 7200],
                    ['inbound', $k % 2 ? 'Thank you! When will I get the documents?' : 'Great, can we change the date by a week?', $t - 3600],
                    ['outbound', 'Sure, let me check and get back within the hour.', $t - 1800],
                ];
                if ($k < 3) {
                    $msgs[] = ['inbound', 'Okay, waiting for your update 👍', $t];
                }
                foreach ($msgs as [$dir, $text, $at]) {
                    DB::insert('message_logs', ['organization_id' => $orgId, 'channel' => 'whatsapp', 'direction' => $dir, 'recipient' => $digits, 'body' => $text, 'status' => $dir === 'inbound' ? 'received' : 'read', 'related_type' => 'customer', 'related_id' => $cu['id'], 'user_id' => $dir === 'outbound' ? ($cu['lead']['owner'] ?? $adminId) : null, 'created_at' => $ts($at)]);
                    $n++;
                }
            }
            $out['messages'] = $n;
        }

        if (self::tableExists('sales_targets')) {
            $n = 0;
            $reps = array_slice($sales, 1);
            foreach ([0, -1] as $offset) {
                $month = gmdate('Y-m-01', strtotime("first day of $offset month", $now));
                foreach ($reps as $uid) {
                    foreach (['revenue' => round(mt_rand(...self::$p['revenue_target']), -4), 'deals_won' => mt_rand(3, 8), 'leads_converted' => mt_rand(4, 10), 'activities' => mt_rand(40, 90)] as $metric => $value) {
                        DB::insert('sales_targets', ['organization_id' => $orgId, 'user_id' => $uid, 'period_month' => $month, 'metric' => $metric, 'target_value' => $value, 'created_by' => $adminId, 'created_at' => $ts($now), 'updated_at' => $ts($now)]);
                        $n++;
                    }
                }
            }
            $out['targets'] = $n;
        }
        return $out;
    }

    /** Industry custom field values for a lead (keys match the template's custom fields). */
    private static function customFields(): ?array
    {
        if (self::$p['custom'] !== 'travel') {
            return null;
        }
        $dest = ['Bali', 'Maldives', 'Dubai', 'Kashmir', 'Kerala', 'Goa', 'Thailand', 'Switzerland', 'Singapore', 'Ladakh', 'Andaman', 'Vietnam'];
        return [
            'destination' => $dest[mt_rand(0, count($dest) - 1)], 'travel_date' => gmdate('Y-m-d', time() + mt_rand(10, 120) * 86400),
            'travellers' => mt_rand(1, 6), 'nights' => mt_rand(3, 10), 'budget_pp' => mt_rand(25, 180) * 1000,
            'package_type' => ['Honeymoon', 'Family', 'Group', 'Corporate', 'Solo', 'Pilgrimage'][mt_rand(0, 5)],
        ];
    }

    public static function tableExists(string $table): bool
    {
        return (bool) DB::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]);
    }
}
