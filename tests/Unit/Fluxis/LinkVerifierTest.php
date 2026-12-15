<?php

use Fluxis\WooCommerce\Connection\Keys;
use Fluxis\WooCommerce\Connection\Secrets;
use Fluxis\WooCommerce\Connection\Signer;
use Fluxis\WooCommerce\Connection\Verifier;
use Fluxis\WooCommerce\Rest\LinkVerifier;
use Fluxis\WooCommerce\Rest\RateLimiter;
use Fluxis\WooCommerce\Rest\Routes;
use Fluxis\WooCommerce\Support\Logger;
use Tests\Stubs\FrozenClock;
use Tests\Stubs\MemoryNonceStore;
use Tests\Stubs\MemoryWindowCounter;

if (! defined('REST_REQUEST')) {
    define('REST_REQUEST', true);
}

const LINKS_NOW = 1_800_000_000;

beforeEach(function () {
    WpStubState::reset();

    WpStubState::$products = [
        11 => new WC_Product(['id' => 11, 'sku' => 'LAMP-1']),
        12 => new WC_Product(['id' => 12, 'sku' => 'LAMP-2-NEW']),
        13 => new WC_Product(['id' => 13, 'sku' => '']),
    ];
    WpStubState::$orders = [
        7001 => new WC_Order(['id' => 7001, 'order_number' => '7001']),
        7002 => new WC_Order(['id' => 7002, 'order_number' => 'B-7002']),
    ];
    WpStubState::$taxonomyTerms['product_cat'] = [(object) ['term_id' => 21, 'name' => 'Lampen']];
});

it('finds products by SKU or post id and compares the SKU', function () {
    $answer = (new LinkVerifier())->verify(['products' => [
        ['id' => 'LAMP-1', 'sku' => 'lamp-1'],
        ['id' => '12', 'sku' => 'LAMP-2'],
        ['id' => 'GONE-1', 'sku' => 'GONE-1'],
        ['id' => '13', 'sku' => ''],
    ]]);

    expect($answer)->toBe(['products' => [
        ['id' => 'LAMP-1', 'exists' => true, 'matches' => true, 'actual' => 'LAMP-1'],
        ['id' => '12', 'exists' => true, 'matches' => false, 'actual' => 'LAMP-2-NEW'],
        ['id' => 'GONE-1', 'exists' => false, 'matches' => false],
        ['id' => '13', 'exists' => true, 'matches' => false, 'actual' => ''],
    ]]);
});

it('finds orders by id and compares the order number, and categories by term id', function () {
    $answer = (new LinkVerifier())->verify([
        'orders' => [['id' => '7001', 'number' => '7001'], ['id' => '7002', 'number' => '7002'], ['id' => '9999', 'number' => '9999'], ['id' => 'abc', 'number' => 'abc']],
        'categories' => [['id' => '21'], ['id' => 404]],
    ]);

    expect($answer['orders'])->toBe([
        ['id' => '7001', 'exists' => true, 'matches' => true, 'actual' => '7001'],
        ['id' => '7002', 'exists' => true, 'matches' => false, 'actual' => 'B-7002'],
        ['id' => '9999', 'exists' => false, 'matches' => false],
        ['id' => 'abc', 'exists' => false, 'matches' => false],
    ])->and($answer['categories'])->toBe([
        ['id' => '21', 'exists' => true, 'matches' => true, 'actual' => 'Lampen'],
        ['id' => '404', 'exists' => false, 'matches' => false],
    ]);
});

it('refuses more than 200 items per kind, and items without an id', function (mixed $body, array $fields) {
    expect(LinkVerifier::errors($body))->toBe($fields);
})->with([
    'too many' => [['products' => array_fill(0, 201, ['id' => 'X', 'sku' => 'X'])], ['products' => 'products must contain at most 200 items.']],
    'exactly the limit' => [['orders' => array_fill(0, 200, ['id' => '1', 'number' => '1'])], []],
    'no id' => [['categories' => [['name' => 'x']]], ['categories' => 'categories[0].id is required.']],
    'not a list' => [['products' => ['a' => ['id' => 'x']]], ['products' => 'products must be an array.']],
    'not an object' => ['nope', ['body' => 'The body must be a JSON object.']],
    'nothing asked' => [[], []],
]);

it('serves POST links/verify only to a signed request', function () {
    $secret = str_repeat("\x24", 32);
    WpStubState::$options[Secrets::OPTION_CONNECTION] = [
        'connection_id' => '01JCONN',
        'tenant_url' => 'https://acme.fluxis.app',
        'secret' => Secrets::encrypt($secret, Secrets::encryptionKey()),
    ];
    $routes = new Routes(new Secrets(), new Verifier(new FrozenClock(LINKS_NOW), new MemoryNonceStore()), new RateLimiter(new MemoryWindowCounter()), new Logger());
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $path = '/wp-json/fluxis/v1/links/verify';
    $_SERVER['REQUEST_URI'] = $path;
    $body = (string) json_encode(['protocol' => 1, 'products' => [['id' => 'LAMP-1', 'sku' => 'LAMP-1']]]);

    $unsigned = new WP_REST_Request('POST', '/fluxis/v1/links/verify', [], $body);
    $response = $routes->authenticate(null, new WP_REST_Server(), $unsigned);

    expect($response->get_status())->toBe(401)
        ->and($response->get_data()['error'])->toBe('signature_invalid')
        ->and($routes->permission($unsigned))->toBeInstanceOf(WP_Error::class);

    $headers = [];

    foreach ((new Signer(new FrozenClock(LINKS_NOW), fn() => str_repeat('d', 32)))->headers('01JCONN', Keys::fluxisToWoocommerce($secret), 'POST', $path, $body) as $name => $value) {
        $headers[strtolower(str_replace('-', '_', $name))] = $value;
    }

    $signed = new WP_REST_Request('POST', '/fluxis/v1/links/verify', $headers, $body);

    expect($routes->authenticate(null, new WP_REST_Server(), $signed))->toBeNull()
        ->and($routes->permission($signed))->toBeTrue();

    $answer = $routes->verifyLinks($signed);

    expect($answer->get_status())->toBe(200)
        ->and($answer->get_data()['products'])->toBe([['id' => 'LAMP-1', 'exists' => true, 'matches' => true, 'actual' => 'LAMP-1']]);
});

it('registers the route', function () {
    $routes = new Routes(new Secrets(), new Verifier(new FrozenClock(LINKS_NOW), new MemoryNonceStore()), new RateLimiter(new MemoryWindowCounter()), new Logger());
    $routes->registerRoutes();

    expect(WpStubState::$restRoutes)->toHaveKey('fluxis/v1/links/verify')
        ->and(WpStubState::$restRoutes['fluxis/v1/links/verify']['methods'])->toBe(WP_REST_Server::CREATABLE);
});
