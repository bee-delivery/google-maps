<?php

namespace BeeDelivery\GoogleMaps\Utils;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class Connection
{
    protected $key;

    /*
     * Pega valores no arquivo de configuração do pacote e atribui às variáveis
     * para utilização na classe.
     *
     * @return void
     */
    public function __construct()
    {
        $this->key = config('googlemaps.key');
    }

    /*
     * Realiza uma solicitação get padrão utilizando
     * Bearer Authentication.
     *
     * Em caso de falha de rede, HTTP 4xx/5xx sem corpo de erro do Google ou
     * corpo inválido, retorna ['error' => true, 'code' => int, 'response' => string].
     *
     * @param string $url
     * @param array|null $params
     * @return array
     */
    public function get($url)
    {
        try {
            $url = $url . '&key=' . $this->key;
            $response = Http::withHeaders([
                'Accept' => 'application/json'
            ])->get($url);

            return $this->decode($response);
        } catch (\Throwable $e) {
            return $this->exceptionToError($e);
        }
    }

    /*
     * Realiza uma solicitação post padrão utilizando
     * Bearer Authentication.
     *
     * Em caso de falha de rede, HTTP 4xx/5xx sem corpo de erro do Google ou
     * corpo inválido, retorna ['error' => true, 'code' => int, 'response' => string].
     *
     * @param string $url
     * @param array $data
     * @return array
     */
    public function post(string $url, array $data, string $fieldMask = '*', array $headers = [])
    {
        if (empty($headers)) {
            $headers = [
                'Content-Type' => 'application/json',
                'X-Goog-Api-Key' => $this->key,
                'X-Goog-FieldMask' => $fieldMask,
            ];
        }
        try {
            $response = Http::withHeaders($headers)->post($url, $data);

            return $this->decode($response);
        } catch (\Throwable $e) {
            return $this->exceptionToError($e);
        }
    }

    /*
     * Padroniza o retorno de erro do pacote.
     *
     * @param int $code
     * @param string $message
     * @return array
     */
    public static function error(int $code, string $message): array
    {
        return [
            'error' => true,
            'code' => $code,
            'response' => self::redact($message),
        ];
    }

    /*
     * Identifica uma resposta de erro, seja o erro padronizado da Connection
     * (['error' => true, ...]) ou o corpo de erro das APIs novas do Google
     * (['error' => ['code' => ..., 'message' => ..., 'status' => ...]]), e
     * devolve o array de erro no formato do pacote. Retorna null se não for erro.
     *
     * @param mixed $response
     * @return array|null
     */
    public static function failure($response): ?array
    {
        if (!is_array($response) || !isset($response['error'])) {
            return null;
        }

        if (is_array($response['error'])) {
            $message = self::redact((string) ($response['error']['message'] ?? $response['error']['status'] ?? 'Unknown Google API error'));

            return [
                'code' => (int) ($response['error']['code'] ?? 0),
                'message' => $message,
                'response' => $message,
            ];
        }

        return self::error(
            (int) ($response['code'] ?? 0),
            (string) ($response['response'] ?? 'Unknown error')
        );
    }

    /*
     * Remove a chave da API de qualquer texto (URLs, mensagens de exceção).
     *
     * @param string $message
     * @return string
     */
    public static function redact(string $message): string
    {
        $message = preg_replace('/([?&]key=)[^&\s"\'<>]*/i', '$1***', $message) ?? $message;

        $key = config('googlemaps.key');
        if (is_string($key) && $key !== '') {
            $message = str_replace($key, '***', $message);
        }

        return $message;
    }

    /*
     * Decodifica o corpo da resposta. Corpos de erro do Google
     * (['error' => [...]]) são devolvidos como vieram para que cada serviço
     * os trate; qualquer outra falha vira o erro padronizado do pacote.
     *
     * @param Response $response
     * @return array
     */
    private function decode(Response $response): array
    {
        $body = (string) $response->body();
        $decoded = json_decode($body, true);

        if ($response->failed()) {
            if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
                return $decoded;
            }

            return self::error($response->status(), $this->describeHttpFailure($response, $decoded, $body));
        }

        if (!is_array($decoded)) {
            return self::error(502, 'Invalid JSON response from Google (HTTP ' . $response->status() . ')' . $this->bodyExcerpt($body));
        }

        return $decoded;
    }

    private function describeHttpFailure(Response $response, $decoded, string $body): string
    {
        if (is_array($decoded) && isset($decoded['status']) && is_string($decoded['status'])) {
            $message = $decoded['status'];
            if (!empty($decoded['error_message'])) {
                $message .= ': ' . $decoded['error_message'];
            }

            return $message;
        }

        return trim('HTTP ' . $response->status() . ' ' . $response->reason()) . $this->bodyExcerpt($body);
    }

    private function bodyExcerpt(string $body): string
    {
        $body = trim($body);
        if ($body === '') {
            return ' (empty body)';
        }

        return ': ' . mb_substr($body, 0, 200);
    }

    private function exceptionToError(\Throwable $e): array
    {
        if ($e instanceof ConnectionException) {
            return self::error(0, 'Connection error: ' . $e->getMessage());
        }

        return self::error((int) $e->getCode(), $e->getMessage());
    }
}
