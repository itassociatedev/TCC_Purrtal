<?php

use App\Http\Middleware\CompressResponse;
use Illuminate\Http\Request;

function compressed(string $type, string $body, string $accept = 'gzip, br')
{
    $request = Request::create('/', 'GET', server: ['HTTP_ACCEPT_ENCODING' => $accept]);

    return (new CompressResponse)->handle($request, fn () => response($body, 200, ['Content-Type' => $type]));
}

it('gzips large pages and data only', function () {
    $body = str_repeat('asset ', 1000);

    $response = compressed('application/json', $body);
    expect($response->headers->get('Content-Encoding'))->toBe('gzip')
        ->and(gzdecode($response->getContent()))->toBe($body);

    expect(compressed('application/pdf', $body)->getContent())->toBe($body)
        ->and(compressed('application/json', 'small')->getContent())->toBe('small')
        ->and(compressed('text/html', $body, 'identity')->getContent())->toBe($body);
});
