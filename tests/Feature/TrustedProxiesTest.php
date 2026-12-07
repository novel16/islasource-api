<?php

use Illuminate\Support\Facades\Route;

test('trusted proxy config forwards real client ip and https scheme from configured proxy', function () {
    config()->set('trustedproxy.proxies', '127.0.0.1');

    Route::get('/_test/proxy-check', fn () => response()->json([
        'ip' => request()->ip(),
        'secure' => request()->isSecure(),
    ]));

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.42',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->getJson('http://localhost/_test/proxy-check')
        ->assertOk()
        ->assertJson([
            'ip' => '203.0.113.42',
            'secure' => true,
        ]);
});

test('trusted proxy config ignores spoofed forwarding headers from untrusted ip', function () {
    config()->set('trustedproxy.proxies', '127.0.0.1');

    Route::get('/_test/proxy-check', fn () => response()->json([
        'ip' => request()->ip(),
        'secure' => request()->isSecure(),
    ]));

    $this->withServerVariables([
        'REMOTE_ADDR' => '198.51.100.9',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.42',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->getJson('http://localhost/_test/proxy-check')
        ->assertOk()
        ->assertJson([
            'ip' => '198.51.100.9',
            'secure' => false,
        ]);
});
