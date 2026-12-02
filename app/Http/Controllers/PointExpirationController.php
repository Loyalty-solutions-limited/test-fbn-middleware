<?php

namespace App\Http\Controllers;

use Exception;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;


class PointExpirationController extends Controller
{
    protected $url;

    public function __construct()
    {
        $this->url = config('externalservices.POINTS_TO_CASH_URL');
        if (!$this->url) {
            throw new Exception('Service Url expected');
        }
    }

    public function expire(Request $request)
    {
        $input = $request->all();
        if (isset($input['membershipId']) && is_int($input['membershipId'])) {
            $input['membershipId'] = (string) $input['membershipId'];
        }

        $validator = Validator::make($input, [
            'transactionRef'       => ['required', 'string', 'max:36'],
            'transactionDate'      => ['required', 'date_format:Y-m-d\TH:i:s.v'],
            'membershipId'         => ['required', 'string', 'max:10'],
            'balanceBefore'        => ['nullable', 'numeric'],
            'balanceAfter'         => ['nullable', 'numeric'],
            'points'               => ['required', 'numeric', 'gt:0'],
            'amount'               => ['required', 'numeric', 'gt:0'],
            'transactionChannel'   => ['nullable', 'string', 'required_without:channelAccount'],
            'channelAccount'       => ['nullable', 'string', 'required_without:transactionChannel'],
            'sourceTransactionRef' => ['nullable', 'string'],
        ]);

        
        $validator->after(function ($validator) use ($input) {
            if (filled($input['transactionChannel'] ?? null) && filled($input['channelAccount'] ?? null)) {
                $validator->errors()->add('transactionChannel', 'Provide either transactionChannel or channelAccount, not both.');
            }
        });

        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->messages() as $field => $messages) {
                foreach ($messages as $message) {
                    $errors[] = ['field' => $field, 'errorMessage' => $message];
                }
            }

            return response()->json([
                'errors'          => $errors,
                'responseCode'    => '1001',
                'responseMessage' => $errors[0]['errorMessage'],
            ], 400);
        }

        $payload = $validator->validated();
        foreach (['points', 'amount', 'balanceBefore', 'balanceAfter'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = 0 + $payload[$field];
            }
        }

        $url = $this->url . 'PointToCash/Expiration';

        try {
            $response = $this->makeGuzzle($url, $payload);
        } catch (ConnectionException $e) {
            Log::warning('Point expiration: no response from FirstBank', [
                'transactionRef' => $payload['transactionRef'],
                'membershipId'   => $payload['membershipId'],
                'error'          => $e->getMessage(),
            ]);

            return $this->retryable(504);
        } catch (TransferException $e) {
            Log::error('Point expiration: request to FirstBank failed mid-flight', [
                'transactionRef' => $payload['transactionRef'],
                'membershipId'   => $payload['membershipId'],
                'error'          => $e->getMessage(),
            ]);

            return $this->retryable(502);
        }

        $body = $response->json();

        Log::info('Point expiration', [
            'transactionRef' => $payload['transactionRef'],
            'membershipId'   => $payload['membershipId'],
            'httpStatus'     => $response->status(),
            'responseCode'   => is_array($body) ? ($body['responseCode'] ?? null) : null,
        ]);

        if (!is_array($body) || $response->serverError()) {
            return $this->retryable(502);
        }

        return response()->json($body, $response->status());
    }

  


    
    public function makeGuzzle($url, $data)
    {
        return Http::withOptions(['verify' => false])
            ->timeout(0)
            ->withHeaders([
                'Accept'       => 'application/json',
                'AppId'        => config('externalservices.POINTS_TO_CASH_APPID'),
                'AppKey'       => config('externalservices.POINTS_TO_CASH_APPKEY'),
                'Content-Type' => 'application/json',
                'Cookie'       => 'ARRAffinity=8cb9eb8a9c8e49bb32964ef5e087477636164e3b1bd119e62b62b2d516d04b33; ARRAffinitySameSite=8cb9eb8a9c8e49bb32964ef5e087477636164e3b1bd119e62b62b2d516d04b33',
            ])
            ->post($url, $data);
    }

    private function retryable(int $status)
    {
        return response()->json([
            'postingTransactionReference' => null,
            'responseCode'                => '1004',
            'responseMessage'             => 'No response from FirstBank; retry with the same transactionRef',
        ], $status);
    }
}
