<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support;

use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;

/** The fictional tracking account, and responses built from the recorded one. */
final class TrackingFixtures
{
    public const string USERNAME = 'tracking-user';

    public const string PASSWORD = 'tracking-secret';

    public const string ENDPOINT = 'https://customerservices.post.at/api/v1/GetParcelDetail?format=json';

    /** The parcel of the recorded response. */
    public const string PARCEL = '1012345500000000000016';

    /** The second parcel of multiParcelResponse(). */
    public const string SECOND_PARCEL = '1012345500000000000023';

    /**
     * The container's tracker, built with the fictional account and these
     * settings under post-plc.tracking.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function tracker(array $settings = []): ParcelTracker
    {
        foreach (['username' => self::USERNAME, 'password' => self::PASSWORD, ...$settings] as $key => $value) {
            config()->set("post-plc.tracking.{$key}", $value);
        }

        app()->forgetInstance(ParcelTracker::class);

        return app(ParcelTracker::class);
    }

    /**
     * The recorded response; $values replace its top-level fields.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function response(array $values = []): array
    {
        $json = (string) file_get_contents(__DIR__.'/../Fixtures/tracking/GetParcelDetail.json');

        return [...json_decode($json, true, flags: JSON_THROW_ON_ERROR), ...$values];
    }

    /**
     * The recorded response with one parcel, whose fields $values replace.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function responseWithParcel(array $values): array
    {
        $response = self::response();
        $response['Parcels'][0] = [...$response['Parcels'][0], ...$values];

        return $response;
    }

    /**
     * The recorded response with one event, whose fields $values replace.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function responseWithEvent(array $values): array
    {
        return self::responseWithParcel(['ParcelEvents' => [[...self::response()['Parcels'][0]['ParcelEvents'][0], ...$values]]]);
    }

    /**
     * The recorded response with a second parcel, which has the same events in
     * reverse order.
     *
     * @return array<string, mixed>
     */
    public static function multiParcelResponse(): array
    {
        $response = self::response();
        $parcel = $response['Parcels'][0];

        $response['Parcels'][] = [
            ...$parcel,
            'IdentCode' => self::SECOND_PARCEL,
            'ReferenceIdentCode' => self::SECOND_PARCEL,
            'Weight' => 1.5,
            'ParcelEvents' => array_reverse($parcel['ParcelEvents']),
        ];

        return $response;
    }
}
