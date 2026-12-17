<?php
use App\Core\DB;

return [
    'login page renders' => function (TestClient $c) {
        $r = $c->get('/login');
        Assert::status(200, $r);
        Assert::contains('Welcome back', $r->body);
    },
    'user can log in and is redirected to dashboard' => function (TestClient $c) {
        $r = $c->post('/login', ['email' => 'admin@a.test', 'password' => 'Secret123']);
        Assert::redirectTo('/dashboard', $r);
        Assert::true(App\Core\Session::get('auth_user_id') > 0, 'session set');
    },
    'wrong password is rejected' => function (TestClient $c) {
        $r = $c->post('/login', ['email' => 'admin@a.test', 'password' => 'nope']);
        Assert::true($r->isRedirect());
        Assert::true(!App\Core\Session::get('auth_user_id'), 'not logged in');
    },
    'csrf token is required' => function (TestClient $c) {
        $r = $c->post('/login', ['email' => 'admin@a.test', 'password' => 'Secret123', '_token' => 'bad']);
        Assert::true($r->isRedirect() || $r->status === 419);
        Assert::true(!App\Core\Session::get('auth_user_id'), 'not logged in');
    },
    'org user cannot reach super admin panel' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $r = $c->get('/admin');
        Assert::redirectTo('/admin/login', $r);
    },
    'super admin can log in' => function (TestClient $c) {
        $r = $c->post('/admin/login', ['email' => 'root@platform.test', 'password' => 'Secret123']);
        Assert::redirectTo('/admin', $r);
    },
    'guests are redirected to login' => function (TestClient $c) {
        Assert::redirectTo('/login', $c->get('/leads'));
    },
];
