<?php

use App\Services\Images\WikimediaClient;

it('asks for a standard copy instead of a small original', function (string $url, int $width, string $expected) {
    expect(WikimediaClient::standardCopy($url, $width))->toBe($expected);
})->with([
    'just under 1000' => ['https://upload.wikimedia.org/wikipedia/commons/9/99/Emiliano_Zapata4.jpg?utm_source=es.wikipedia.org', 970, 'https://thumb.wikimedia.org/wikipedia/commons/thumb/9/99/Emiliano_Zapata4.jpg/960px-Emiliano_Zapata4.jpg'],
    'smaller' => ['https://upload.wikimedia.org/wikipedia/commons/6/61/Jos%C3%A9_Morelos.png', 662, 'https://thumb.wikimedia.org/wikipedia/commons/thumb/6/61/Jos%C3%A9_Morelos.png/500px-Jos%C3%A9_Morelos.png'],
    'already a copy' => ['https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ae/J.jpg/1280px-J.jpg', 3000, 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ae/J.jpg/1280px-J.jpg'],
    'too small for any copy' => ['https://upload.wikimedia.org/wikipedia/commons/a/ae/J.jpg', 200, 'https://upload.wikimedia.org/wikipedia/commons/a/ae/J.jpg'],
]);
