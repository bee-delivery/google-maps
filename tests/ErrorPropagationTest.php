<?php

namespace Tests;

use BeeDelivery\GoogleMaps\DTOs\WaypointDTO;
use BeeDelivery\GoogleMaps\Exceptions\RouteMatrixException;
use BeeDelivery\GoogleMaps\Services\Autocomplete;
use BeeDelivery\GoogleMaps\Services\Geocoding;
use BeeDelivery\GoogleMaps\Services\Places;
use BeeDelivery\GoogleMaps\Services\RouteMatrix;
use BeeDelivery\GoogleMaps\Services\Routes;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

/**
 * Garante que falhas do Google (rede, HTTP 5xx sem corpo, status não-OK do
 * Geocoding) chegam ao consumidor como erro real, no formato
 * ['code' => int, 'response' => string], e nunca vazam a chave da API.
 * Todas as chamadas HTTP são simuladas com Http::fake().
 */
class ErrorPropagationTest extends OrchestraTestCase
{
    private const KEY = 'test-secret-api-key';

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('googlemaps', require __DIR__ . '/../config/googlemaps.php');
        $app['config']->set('googlemaps.key', self::KEY);
    }

    private function fakeNetworkFailure(): void
    {
        Http::fake(function (Request $request) {
            throw new ConnectException(
                'cURL error 28: Operation timed out after 30000 milliseconds for ' . $request->url(),
                $request->toPsrRequest()
            );
        });
    }

    private function assertIsFailure(array $response, int $code, string $messageContains): void
    {
        $this->assertArrayHasKey('code', $response);
        $this->assertSame($code, $response['code']);
        $this->assertIsString($response['response']);
        $this->assertStringContainsString($messageContains, $response['response']);
        $this->assertStringNotContainsString(self::KEY, json_encode($response));
    }

    public function testGeocodeReturnsTheNetworkErrorWithoutLeakingTheKey(): void
    {
        $this->fakeNetworkFailure();

        $response = (new Geocoding())->geocode('Rua 13 de Maio, 47', 'address');

        $this->assertIsFailure($response, 0, 'cURL error 28: Operation timed out');
        $this->assertStringContainsString('key=***', $response['response']);
    }

    public function testAutocompleteReturnsTheNetworkError(): void
    {
        $this->fakeNetworkFailure();

        $response = (new Autocomplete())->query('Rua Blumenau');

        $this->assertIsFailure($response, 0, 'cURL error 28: Operation timed out');
    }

    public function testGeocodeReturnsHttp500WithEmptyBodyAsError(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $response = (new Geocoding())->geocode('abc', 'place_id');

        $this->assertIsFailure($response, 500, 'HTTP 500');
    }

    /**
     * @dataProvider postEndpointsProvider
     */
    public function testPostEndpointsReturnHttp500WithEmptyBodyAsError(callable $call): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertIsFailure($call(), 500, 'HTTP 500');
    }

    public function postEndpointsProvider(): array
    {
        return [
            'autocomplete' => [fn () => (new Autocomplete())->query('Rua Blumenau')],
            'places' => [fn () => (new Places())->places('Rua Blumenau')],
            'routes' => [fn () => (new Routes())->routes(
                ['lat' => -26.30, 'lng' => -48.84],
                ['lat' => -26.31, 'lng' => -48.85],
                [['lat' => -26.32, 'lng' => -48.86], ['lat' => -26.33, 'lng' => -48.87]]
            )],
        ];
    }

    public function testNewApiErrorBodyKeepsItsShapeAndGainsResponse(): void
    {
        Http::fake(['*' => Http::response([
            'error' => ['code' => 403, 'message' => 'API key not valid.', 'status' => 'PERMISSION_DENIED'],
        ], 403)]);

        $response = (new Autocomplete())->query('Rua Blumenau');

        $this->assertSame(403, $response['code']);
        $this->assertSame('API key not valid.', $response['message']);
        $this->assertSame('API key not valid.', $response['response']);
    }

    /**
     * @dataProvider geocodingErrorStatusProvider
     */
    public function testGeocodeTurnsNonOkStatusIntoError(string $status, int $code): void
    {
        Http::fake(['*' => Http::response([
            'error_message' => 'Something went wrong with key=' . self::KEY,
            'results' => [],
            'status' => $status,
        ], 200)]);

        $response = (new Geocoding())->geocode('abc', 'place_id');

        $this->assertIsFailure($response, $code, $status . ': Something went wrong');
        $this->assertSame($status, $response['status']);
        $this->assertArrayNotHasKey('addresses', $response);
    }

    public function geocodingErrorStatusProvider(): array
    {
        return [
            'REQUEST_DENIED' => ['REQUEST_DENIED', 403],
            'OVER_QUERY_LIMIT' => ['OVER_QUERY_LIMIT', 429],
            'INVALID_REQUEST' => ['INVALID_REQUEST', 400],
            'UNKNOWN_ERROR' => ['UNKNOWN_ERROR', 502],
        ];
    }

    public function testGeocodeKeepsZeroResultsAsAnEmptyList(): void
    {
        Http::fake(['*' => Http::response(['results' => [], 'status' => 'ZERO_RESULTS'], 200)]);

        $response = (new Geocoding())->geocode('abc', 'place_id');

        $this->assertSame(['addresses' => []], $response);
    }

    public function testGeocodeSuccessKeepsItsShape(): void
    {
        Http::fake(['*' => Http::response([
            'results' => [[
                'address_components' => [
                    ['long_name' => '47', 'short_name' => '47', 'types' => ['street_number']],
                    ['long_name' => 'Rua Treze de Maio', 'short_name' => 'R. Treze de Maio', 'types' => ['route']],
                    ['long_name' => 'Centro', 'short_name' => 'Centro', 'types' => ['sublocality_level_1']],
                    ['long_name' => 'Rio de Janeiro', 'short_name' => 'Rio de Janeiro', 'types' => ['administrative_area_level_2']],
                    ['long_name' => 'Rio de Janeiro', 'short_name' => 'RJ', 'types' => ['administrative_area_level_1']],
                    ['long_name' => 'Brasil', 'short_name' => 'BR', 'types' => ['country']],
                    ['long_name' => '20031-007', 'short_name' => '20031-007', 'types' => ['postal_code']],
                ],
                'formatted_address' => 'R. Treze de Maio, 47 - Centro, Rio de Janeiro - RJ, 20031-007, Brasil',
                'geometry' => ['location' => ['lat' => -22.9, 'lng' => -43.17]],
            ]],
            'status' => 'OK',
        ], 200)]);

        $response = (new Geocoding())->geocode('abc', 'place_id');

        $this->assertSame([
            'addresses' => [[
                'address' => [
                    'street' => 'Rua Treze de Maio',
                    'number' => '47',
                    'neighborhood' => 'Centro',
                    'zipcode' => '20031007',
                    'complement' => '',
                    'city' => 'Rio de Janeiro',
                    'state' => 'RJ',
                    'country' => 'Brasil',
                    'formatted' => 'R. Treze de Maio, 47 - Centro, Rio de Janeiro - RJ, 20031-007, Brasil',
                ],
                'lat' => -22.9,
                'lng' => -43.17,
                'partial' => false,
            ]],
        ], $response);
    }

    public function testAutocompleteSuccessKeepsItsShape(): void
    {
        Http::fake(['*' => Http::response([
            'suggestions' => [[
                'placePrediction' => [
                    'placeId' => 'abc123',
                    'text' => ['text' => 'Rua Blumenau, Joinville - SC, Brasil'],
                    'structuredFormat' => [
                        'mainText' => ['text' => 'Rua Blumenau'],
                        'secondaryText' => ['text' => 'Joinville - SC, Brasil'],
                    ],
                    'types' => ['route', 'geocode'],
                ],
            ]],
        ], 200)]);

        $response = (new Autocomplete())->query('Rua Blumenau');

        $this->assertSame([
            'predictions' => [[
                'description' => 'Rua Blumenau, Joinville - SC, Brasil',
                'placeId' => 'abc123',
                'mainText' => 'Rua Blumenau',
                'secondaryText' => 'Joinville - SC, Brasil',
                'is_establishment' => false,
            ]],
        ], $response);
    }

    public function testRouteMatrixThrowsWithTheGoogleErrorMessage(): void
    {
        Http::fake(['*' => Http::response([
            'error' => ['code' => 403, 'message' => 'Routes API has not been used in project 123', 'status' => 'PERMISSION_DENIED'],
        ], 403)]);

        $this->expectException(RouteMatrixException::class);
        $this->expectExceptionMessage('Routes API has not been used in project 123');

        (new RouteMatrix())->getRouteMatrix(
            [new WaypointDTO('-26.30', '-48.84'), new WaypointDTO('-26.32', '-48.86')],
            [new WaypointDTO('-26.31', '-48.85'), new WaypointDTO('-26.33', '-48.87')]
        );
    }

    public function testRouteMatrixThrowsOnHttp500WithEmptyBody(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->expectException(RouteMatrixException::class);
        $this->expectExceptionMessage('HTTP 500');

        (new RouteMatrix())->getRouteMatrix(
            [new WaypointDTO('-26.30', '-48.84'), new WaypointDTO('-26.32', '-48.86')],
            [new WaypointDTO('-26.31', '-48.85'), new WaypointDTO('-26.33', '-48.87')]
        );
    }

    public function testPlacesWithoutResultsReturnsAnEmptyList(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        $this->assertSame(['addresses' => []], (new Places())->places('lugar inexistente'));
    }
}
