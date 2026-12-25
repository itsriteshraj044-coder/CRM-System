<?php
declare(strict_types=1);

/** Existing installs: roll out Campaigns, Inbox, Documents & E-Sign, Projects, Online Payments and Customer Portal. */
return static function (): void {
    App\Services\ModuleRollout::apply(
        ['campaigns', 'inbox', 'documents', 'projects', 'online_payments', 'portal'],
        ['campaigns', 'inbox', 'documents', 'projects', 'payments', 'portal']
    );
};
