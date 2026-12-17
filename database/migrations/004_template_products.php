<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\DB;

/**
 * Existing installs: give built-in industry templates the product catalogue that was added to
 * config/industries.php. Only templates whose product list is still empty are touched, so a super
 * admin's own edits are never overwritten.
 */
return static function (): void {
    foreach (Config::get('industries') as $slug => $tpl) {
        $row = DB::first('SELECT id, config FROM industry_templates WHERE slug = ? AND is_system = 1', [$slug]);
        if (!$row || empty($tpl['products'])) {
            continue;
        }
        $config = json_decode((string) $row['config'], true) ?: [];
        if (!empty($config['products'])) {
            continue;
        }
        $config['products'] = $tpl['products'];
        DB::update('industry_templates', ['config' => $config, 'updated_at' => DB::now()], ['id' => $row['id']]);
    }
};
