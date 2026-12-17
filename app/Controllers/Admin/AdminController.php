<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;

/** Base for super admin controllers (admin layout). */
abstract class AdminController extends Controller
{
    protected string $layout = 'layouts/admin';
}
