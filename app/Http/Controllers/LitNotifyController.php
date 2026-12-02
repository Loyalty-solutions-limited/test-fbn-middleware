<?php

namespace App\Http\Controllers;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;


class LitNotifyController extends Controller
{
    protected $url;
    protected $secret;

    public function __construct()
    {
        $this->url = config('externalservices.LIT_WEBHOOK_URL');
        $this->secret = config('externalservices.LIT_WEBHOOK_SECRET');
        if (!$this->url || !$this->secret) {
            throw new Exception('Service Url expected');
        }
    }

    public function notify(Request $request)
    {
        $input = $request->all();
        if (isset($input['membershipId']) && is_int($input['membershipId'])) {
            $input['membershipId'] = (string) $input['membershipId'];
        }

        $validator = Validator::make($input, [
            'eventId'              => ['required', 'string', 'max:100'],
            'membershipId'         => ['required', 'string', 'max:20'],
            'points'               => ['required', 'numeric', 'gt:0'],
            'transactionType'      => ['required', 'string', 'max:50'],
            'transactionReference' => ['required', 'string', 'max:100'],
            'transactionAmount'    => ['nullable', 'numeric'],
            'earnedAt'             => ['nullable', 'date_format:Y-m-d\TH:i:s\Z'],
            'balanceAfter'         => ['nullable', 'numeric'],
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();

            return response()->json([
                'isSuccessful' => false,
                'response'     => [
                    'description' => $errors->first(),
                    'errors'      => $errors->messages(),
                ],
            ], 400);
        }

        $payload = array_filter($validator->validated(), function ($value) {
            return $value !== null;
        });
        foreach (['points', 'transactionAmount', 'balanceAfter'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = 0 + $payload[$field];
            }
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $this->secret);

        try {
            $response = $this->makeGuzzle($this->url, $body, $timestamp, $signature);
        } catch (ConnectionException $e) {
            Log::warning('LIT points notification: no response from LIT', [
                'eventId'      => $payload['eventId'],
                'membershipId' => $payload['membershipId'],
                'error'        => $e->getMessage(),
            ]);

            return $this->retryable(504);
        }

        $responseBody = $response->json();

        Log::info('LIT points notification', [
            'eventId'      => $payload['eventId'],
            'membershipId' => $payload['membershipId'],
            'httpStatus'   => $response->status(),
            'duplicate'    => is_array($responseBody) ? ($responseBody['data']['duplicate'] ?? null) : null,
        ]);

        if (!is_array($responseBody) || $response->serverError()) {
            return $this->retryable(502);
        }

        return response()->json($responseBody, $response->status());
    }

   
    public function makeGuzzle($url, $body, $timestamp, $signature)
    {
        return Http::withOptions(['verify' => false])
            ->timeout(0)
            ->withHeaders([
                'Accept'                   => 'application/json',
                'X-FirstRewards-Timestamp' => $timestamp,
                'X-FirstRewards-Signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->post($url);
    }

    private function retryable(int $status)
    {
        return response()->json([
            'isSuccessful' => false,
            'response'     => [
                'description' => 'No response from LIT; retry with the same eventId',
            ],
        ], $status);
    }
}
