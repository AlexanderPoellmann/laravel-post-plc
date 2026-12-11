<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PostTrackingException;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ShipmentTracking;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/**
 * Assert that neither the message, the properties, the stack trace of the
 * package's frames nor a previous exception contains one of $secrets.
 *
 * @param  list<string>  $secrets
 */
function expectNoSecrets(Throwable $exception, array $secrets): void
{
    $frames = array_filter(
        $exception->getTrace(),
        static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'AlexanderPoellmann\\LaravelPostPlc\\')
            && ! str_contains($frame['class'], '\\Tests\\'),
    );
    $content = print_r([$exception->getMessage(), get_object_vars($exception), $frames], true);

    expect($exception->getPrevious())->toBeNull()
        ->and($frames)->not->toBeEmpty();

    foreach ($secrets as $secret) {
        expect($content)->not->toContain($secret);
    }
}

it('sends the parcel number as JSON with Basic auth', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);

    TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL);

    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://customerservices.post.at/api/v1/GetParcelDetail?format=json'
        && $request->header('Authorization') === ['Basic '.base64_encode('tracking-user:tracking-secret')]
        && $request->header('Content-Type') === ['application/json']
        && $request->body() === '{"IdentCode":"1012345500000000000016","WithDescription":true}');
});

it('sends the debitor number when it is configured', function (string|int $debitorNumber): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);

    TrackingFixtures::tracker(['debitor_number' => $debitorNumber])->find(TrackingFixtures::PARCEL);

    Http::assertSent(static fn (Request $request): bool => $request->data() === [
        'IdentCode' => TrackingFixtures::PARCEL,
        'WithDescription' => true,
        'DebitorNumber' => '231254',
    ]);
})->with(['a string' => ['231254'], 'an integer' => [231254]]);

it('sends $since as FromInsertDate in ISO 8601 with its offset', function (DateTimeInterface $since, string $expected): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);

    TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL, $since);

    Http::assertSent(static fn (Request $request): bool => $request->data() === [
        'IdentCode' => TrackingFixtures::PARCEL,
        'WithDescription' => true,
        'FromInsertDate' => $expected,
    ]);
})->with([
    'winter' => [new DateTimeImmutable('2026-12-10 08:00:00', new DateTimeZone('Europe/Vienna')), '2026-12-10T08:00:00+01:00'],
    'summer' => [new DateTimeImmutable('2026-07-01 08:00:00', new DateTimeZone('Europe/Vienna')), '2026-07-01T08:00:00+02:00'],
    'UTC, mutable, with a fraction' => [new DateTime('2026-12-10 08:00:00.5', new DateTimeZone('UTC')), '2026-12-10T08:00:00+00:00'],
]);

it('uses the configured endpoint and timeouts and follows no redirect', function (): void {
    $options = [];
    Http::fake(function (Request $request, array $received) use (&$options) {
        $options = $received;

        return Http::response('', 302, ['Location' => 'http://elsewhere.invalid/']);
    });

    $tracker = TrackingFixtures::tracker(['endpoint' => ' http://localhost:8080/tracking?format=json ', 'timeout' => '7', 'connect_timeout' => '3']);
    $exception = expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception->status)->toBe(302)
        ->and($options['timeout'])->toBe(7)
        ->and($options['connect_timeout'])->toBe(3)
        ->and($options['allow_redirects'])->toBeFalse();
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->url() === 'http://localhost:8080/tracking?format=json');
});

it('trims the parcel number and rejects a blank one before sending', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);
    $tracker = TrackingFixtures::tracker();

    $tracker->find(' '.TrackingFixtures::PARCEL."\n");

    expect(fn () => $tracker->find('  '))->toThrow(InvalidArgumentException::class, 'A parcel number is required.');
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request['IdentCode'] === TrackingFixtures::PARCEL);
});

it('returns the shipment for status 200', function (string|int $code): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response(['Code' => $code]))]);

    $tracking = TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL);

    expect($tracking)->toBeInstanceOf(ShipmentTracking::class)
        ->and($tracking->CustomerShipmentNr)->toBe('SBX-20261210-01');
})->with(['Code as a string' => ['200'], 'Code as a number' => [200]]);

it('returns null for an unknown parcel', function (int $httpStatus, array|string $body): void {
    Http::fake(['*' => Http::response($body, $httpStatus)]);

    expect(TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL))->toBeNull();
})->with([
    'HTTP 404' => [404, ['Code' => '404', 'Description' => 'Es konnten keine Daten für Ihre Abfrage gefunden werden.', 'ExceptionList' => []]],
    'HTTP 404 without a body' => [404, ''],
    'HTTP 200 with Code 404' => [200, ['Code' => '404', 'Description' => 'Es konnten keine Daten für Ihre Abfrage gefunden werden.', 'ExceptionList' => [], 'Parcels' => null]],
]);

it('throws InvalidPlcConfiguration when Austrian Post refuses the credentials', function (int $httpStatus, array $body): void {
    Http::fake(['*' => Http::response($body, $httpStatus)]);
    $tracker = TrackingFixtures::tracker();

    $exception = expectThrown(InvalidPlcConfiguration::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception->getMessage())->toBe('Austrian Post refused the tracking credentials (status 401). Check post-plc.tracking.username (PLC_TRACKING_USERNAME) and post-plc.tracking.password (PLC_TRACKING_PASSWORD).');
    expectNoSecrets($exception, [TrackingFixtures::USERNAME, TrackingFixtures::PASSWORD]);
})->with([
    'HTTP 401' => [401, ['Message' => 'Authorization has been denied for this request.']],
    'HTTP 200 with Code 401' => [200, ['Code' => '401']],
]);

it('throws PostTrackingException with the exception list for status 400', function (int $httpStatus): void {
    Http::fake(['*' => Http::response([
        'Code' => '400',
        'Description' => 'Zumindest ein Pflichtfeld wurde nicht befüllt.',
        'ExceptionList' => ['Das Pflichtfeld IdentCode wurde nicht korrekt befüllt.', '', ['nested']],
    ], $httpStatus)]);
    $tracker = TrackingFixtures::tracker();

    $exception = expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception->status)->toBe(400)
        ->and($exception->description)->toBe('Zumindest ein Pflichtfeld wurde nicht befüllt.')
        ->and($exception->exceptionList)->toBe(['Das Pflichtfeld IdentCode wurde nicht korrekt befüllt.'])
        ->and($exception->getMessage())->toBe('The tracking request failed with status 400: Zumindest ein Pflichtfeld wurde nicht befüllt. Das Pflichtfeld IdentCode wurde nicht korrekt befüllt.');
})->with(['HTTP 400' => [400], 'HTTP 200 with Code 400' => [200]]);

it('throws PostTrackingException for another status, without quoting the response', function (int $status): void {
    Http::fake(['*' => Http::response(['ExceptionMessage' => 'Erika Mustermann', 'Message' => 'An error has occurred.'], $status)]);
    $tracker = TrackingFixtures::tracker();

    $exception = expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception->getMessage())->toBe("The tracking request failed with status {$status}.")
        ->and($exception->status)->toBe($status)
        ->and($exception->description)->toBeNull()
        ->and($exception->exceptionList)->toBe([]);
    Http::assertSentCount(1);
})->with([500, 503, 429, 403, 204]);

it('throws PostTrackingException when Austrian Post does not respond', function (string $cause, string $message): void {
    Http::fake(['*' => Http::failedConnection($cause)]);
    $tracker = TrackingFixtures::tracker();

    $exception = expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception->getMessage())->toBe($message)
        ->and($exception->status)->toBeNull();
    Http::assertSentCount(1);
})->with([
    'timeout' => [
        'cURL error 28: Operation timed out after 10001 milliseconds for https://customerservices.post.at/',
        "Austrian Post's tracking service did not respond: the connection failed or timed out (cURL error 28).",
    ],
    'connection failure' => [
        'Connection refused for URI https://user:pass@customerservices.post.at/',
        "Austrian Post's tracking service did not respond: the connection failed or timed out.",
    ],
]);

it('throws PostTrackingException for a response that cannot be read', function (array|string $body, string $reason): void {
    Http::fake(['*' => Http::response($body)]);
    $tracker = TrackingFixtures::tracker();

    $exception = expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception->getMessage())->toStartWith("Austrian Post responded to the tracking request, but the response could not be read: {$reason}")
        ->and($exception->status)->toBe(200);
})->with([
    'HTML' => ['<html><body>Wartung</body></html>', 'it is not a JSON object with a Code.'],
    'an empty body' => ['', 'it is not a JSON object with a Code.'],
    'a JSON string' => ['"200"', 'it is not a JSON object with a Code.'],
    'a JSON list' => ['[]', 'it is not a JSON object with a Code.'],
    'no Code' => [['Parcels' => []], 'it is not a JSON object with a Code.'],
    'no Parcels' => [['Code' => '200'], 'it does not have the documented shape'],
    'Parcels as null' => [['Code' => '200', 'Parcels' => null], 'it does not have the documented shape'],
    'Parcels as a string' => [['Code' => '200', 'Parcels' => 'none'], 'it does not have the documented shape'],
    'a parcel that is not an object' => [['Code' => '200', 'Parcels' => ['1012345500000000000016']], 'it does not have the documented shape'],
    'a parcel without an IdentCode' => [fn (): array => TrackingFixtures::responseWithParcel(['IdentCode' => '']), 'it does not have the documented shape'],
    'a weight that is not a number' => [fn (): array => TrackingFixtures::responseWithParcel(['Weight' => 'heavy']), 'it does not have the documented shape'],
    'an event without a timestamp' => [fn (): array => TrackingFixtures::responseWithEvent(['EventTimestamp' => null]), 'it does not have the documented shape'],
    'an event with an impossible timestamp' => [fn (): array => TrackingFixtures::responseWithEvent(['EventTimestamp' => '2026-02-30T10:00:00']), 'it does not have the documented shape'],
]);

it('keeps credentials and response data out of its exceptions', function (Closure $response): void {
    $ignoreArguments = ini_set('zend.exception_ignore_args', '0');
    Http::fake(['*' => $response()]);
    $tracker = TrackingFixtures::tracker();

    try {
        $exception = expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArguments);
    }

    expectNoSecrets($exception, [
        TrackingFixtures::PASSWORD,
        base64_encode(TrackingFixtures::USERNAME.':'.TrackingFixtures::PASSWORD),
        'Erika Mustermann',
    ]);
})->with([
    'no response' => [fn () => Http::failedConnection('cURL error 7: Failed to connect')],
    'an error status' => [fn () => Http::response(['ConsigneeName' => 'Erika Mustermann'], 500)],
    'an unreadable response' => [fn () => Http::response(TrackingFixtures::responseWithEvent(['ConsigneeName' => 'Erika Mustermann', 'Amount' => 'Erika Mustermann']))],
]);
