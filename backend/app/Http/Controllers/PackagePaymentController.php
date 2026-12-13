<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class PackagePaymentController
{
    private const PACKAGES = [
        'SEO' => ['Basic SEO' => 99, 'Standard SEO' => 199, 'Premium SEO' => 299],
        'Google Ads' => ['Basic Google Ads' => 100, 'Standard Google Ads' => 300, 'Premium Google Ads' => 550],
        'Social Ads' => ['Basic Social Ads' => 65, 'Standard Social Ads' => 220, 'Premium Social Ads' => 400],
        'Social Post Design' => ['Basic' => 10, 'Standard' => 55, 'Premium' => 150],
    ];

    private const COUNTRY_CODES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';

    public function config(Request $request): JsonResponse
    {
        $baseUrl = (string) config('services.paypal.base_url');
        $ipCountry = $this->ipCountry($request);
        $isIndianNetwork = $ipCountry === 'IN';

        return response()->json([
            'paypalClientId' => $isIndianNetwork ? null : config('services.paypal.client_id'),
            'paypalEnvironment' => str_contains($baseUrl, 'sandbox.paypal.com') ? 'sandbox' : 'live',
            'ipCountry' => $ipCountry,
            'isIndianCustomer' => $isIndianNetwork,
            'conversionMarkupPercent' => $this->conversionMarkup(),
        ]);
    }

    public function quote(Request $request): JsonResponse
    {
        $pricing = $this->pricingFor($request, $this->validatedQuote($request));
        return $pricing instanceof JsonResponse ? $pricing : response()->json($this->pricingResponse($pricing));
    }

    public function razorpayOrder(Request $request): JsonResponse
    {
        $data = $this->validatedCustomer($request);
        $key = config('services.razorpay.key');
        $secret = config('services.razorpay.secret');
        if (!$key || !$secret) return response()->json(['message' => 'Razorpay is not configured yet. Please contact Sansoft to purchase this package.'], 503);
        $pricing = $this->pricingFor($request, $data);
        if ($pricing instanceof JsonResponse) return $pricing;

        try {
            $response = Http::withBasicAuth($key, $secret)->post('https://api.razorpay.com/v1/orders', [
                'amount' => $pricing['gatewayAmount'], 'currency' => $pricing['currency'], 'receipt' => (string) Str::uuid(),
                'notes' => [
                    'package' => $data['package'], 'tier' => $data['tier'], 'customer_email' => $data['email'],
                    'billing_country' => $pricing['billingCountry'], 'original_usd' => number_format($pricing['originalUsdAmount'], 2, '.', ''),
                    'exchange_rate' => $pricing['exchangeRate'] ? number_format($pricing['exchangeRate'], 6, '.', '') : null,
                    'conversion_markup_percent' => $pricing['markupPercent'] ? number_format($pricing['markupPercent'], 2, '.', '') : null,
                ],
            ]);
            if (!$response->successful() || !$response->json('id')) return response()->json(['message' => 'Razorpay could not create the order. Please try again.'], 502);
            DB::table('package_payments')->insert($this->paymentRow('razorpay', $response->json('id'), $data, $pricing));
            return response()->json(['orderId' => $response->json('id'), 'amount' => $pricing['gatewayAmount'], 'currency' => $pricing['currency'], 'key' => $key, ...$this->pricingResponse($pricing)]);
        } catch (Throwable $error) {
            report($error);
            return response()->json(['message' => 'Payment service is temporarily unavailable.'], 502);
        }
    }

    public function verifyRazorpay(Request $request): JsonResponse
    {
        $data = $request->validate(['razorpay_order_id' => ['required', 'string', 'max:100'], 'razorpay_payment_id' => ['required', 'string', 'max:100'], 'razorpay_signature' => ['required', 'string', 'max:200']]);
        $payment = DB::table('package_payments')->where('gateway', 'razorpay')->where('gateway_order_id', $data['razorpay_order_id'])->first();
        if (!$payment) return response()->json(['message' => 'Payment order not found.'], 404);
        $expected = hash_hmac('sha256', $data['razorpay_order_id'].'|'.$data['razorpay_payment_id'], (string) config('services.razorpay.secret'));
        if (!hash_equals($expected, $data['razorpay_signature'])) return response()->json(['message' => 'Payment signature could not be verified.'], 422);
        $updated = DB::table('package_payments')->where('id', $payment->id)->where('status', '!=', 'paid')->update(['gateway_payment_id' => $data['razorpay_payment_id'], 'status' => 'paid', 'updated_at' => now()]);
        if ($updated) $this->sendPaymentEmail($payment, 'paid', $data['razorpay_payment_id']);
        return response()->json(['message' => 'Payment verified.']);
    }

    public function paypalOrder(Request $request): JsonResponse
    {
        $data = $this->validatedCustomer($request);
        $pricing = $this->pricingFor($request, $data);
        if ($pricing instanceof JsonResponse) return $pricing;
        if ($pricing['currency'] === 'INR') return response()->json(['message' => 'PayPal is unavailable for Indian billing. Please complete payment securely with Razorpay in INR.'], 422);
        try {
            $token = $this->paypalToken();
            if (!$token) return response()->json(['message' => 'PayPal is not configured yet. Please contact Sansoft to purchase this package.'], 503);
            $response = Http::withToken($token)->post(rtrim(config('services.paypal.base_url'), '/').'/v2/checkout/orders', [
                'intent' => 'CAPTURE', 'purchase_units' => [[
                    'reference_id' => (string) Str::uuid(), 'description' => $data['package'].' - '.$data['tier'], 'custom_id' => $data['email'],
                    'amount' => ['currency_code' => 'USD', 'value' => number_format($pricing['originalUsdAmount'], 2, '.', '')],
                ]],
            ]);
            if (!$response->successful() || !$response->json('id')) return response()->json(['message' => 'PayPal could not create the order. Please try again.'], 502);
            DB::table('package_payments')->insert($this->paymentRow('paypal', $response->json('id'), $data, $pricing));
            return response()->json(['orderId' => $response->json('id')]);
        } catch (Throwable $error) {
            report($error);
            return response()->json(['message' => 'Payment service is temporarily unavailable.'], 502);
        }
    }

    public function capturePaypal(Request $request): JsonResponse
    {
        $data = $request->validate(['orderId' => ['required', 'string', 'max:100']]);
        $payment = DB::table('package_payments')->where('gateway', 'paypal')->where('gateway_order_id', $data['orderId'])->first();
        if (!$payment) return response()->json(['message' => 'Payment order not found.'], 404);
        if ($payment->status === 'paid') return response()->json(['message' => 'Payment already confirmed.']);
        try {
            $token = $this->paypalToken();
            if (!$token) return response()->json(['message' => 'PayPal is not configured.'], 503);
            $response = Http::withToken($token)->acceptJson()->withHeaders(['Content-Type' => 'application/json', 'PayPal-Request-Id' => 'capture-'.$payment->gateway_order_id])
                ->send('POST', rtrim(config('services.paypal.base_url'), '/').'/v2/checkout/orders/'.$payment->gateway_order_id.'/capture', ['body' => '{}']);
            $capture = $response->json('purchase_units.0.payments.captures.0');
            $expected = number_format($payment->amount_minor, 2, '.', '');
            if (!$response->successful() || $response->json('status') !== 'COMPLETED' || !$capture || ($capture['status'] ?? null) !== 'COMPLETED' || ($capture['amount']['currency_code'] ?? null) !== 'USD' || ($capture['amount']['value'] ?? null) !== $expected) {
                $this->markFailed($payment, $this->paypalCaptureFailureReason($response, $capture, $expected), $response->json());
                return response()->json(['message' => 'PayPal payment could not be confirmed. Please contact Sansoft if the charge appears on your account.'], 422);
            }
            $updated = DB::table('package_payments')->where('id', $payment->id)->where('status', '!=', 'paid')->update(['gateway_payment_id' => $capture['id'], 'status' => 'paid', 'gateway_payload' => json_encode($response->json()), 'updated_at' => now()]);
            if ($updated) $this->sendPaymentEmail($payment, 'paid', $capture['id']);
            return response()->json(['message' => 'Payment captured.']);
        } catch (Throwable $error) {
            report($error);
            $this->markFailed($payment, 'PayPal payment capture request failed.');
            return response()->json(['message' => 'Payment confirmation is temporarily unavailable.'], 502);
        }
    }

    public function paymentFailed(Request $request): JsonResponse
    {
        $data = $request->validate(['gateway' => ['required', 'in:razorpay,paypal'], 'orderId' => ['required', 'string', 'max:100'], 'reason' => ['nullable', 'string', 'max:500']]);
        $payment = DB::table('package_payments')->where('gateway', $data['gateway'])->where('gateway_order_id', $data['orderId'])->first();
        if (!$payment) return response()->json(['message' => 'Payment order not found.'], 404);
        if ($payment->status === 'paid') return response()->json(['message' => 'Payment already confirmed.']);
        $this->markFailed($payment, $data['reason'] ?? 'Payment was not completed.');
        return response()->json(['message' => 'Payment failure recorded.']);
    }

    private function validatedCustomer(Request $request): array
    {
        return $request->validate([
            'package' => ['required', 'string', 'in:SEO,Google Ads,Social Ads,Social Post Design,Custom Service'], 'tier' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email:rfc', 'max:190'], 'billingCountry' => ['required', 'string', 'size:2'],
            'customAmount' => ['nullable', 'integer', 'min:1', 'max:100000', 'required_if:package,Custom Service'], 'comments' => ['nullable', 'string', 'max:2000', 'required_if:package,Custom Service'],
        ]);
    }

    private function validatedQuote(Request $request): array
    {
        return $request->validate([
            'package' => ['required', 'string', 'in:SEO,Google Ads,Social Ads,Social Post Design,Custom Service'], 'tier' => ['required', 'string', 'max:100'],
            'billingCountry' => ['required', 'string', 'size:2'], 'customAmount' => ['nullable', 'integer', 'min:1', 'max:100000', 'required_if:package,Custom Service'],
        ]);
    }

    private function amount(array $data): int|JsonResponse
    {
        if ($data['package'] === 'Custom Service') return (int) $data['customAmount'];
        $amount = self::PACKAGES[$data['package']][$data['tier']] ?? null;
        return $amount ?? response()->json(['message' => 'The selected package is unavailable.'], 422);
    }

    private function pricingFor(Request $request, array $data): array|JsonResponse
    {
        $billingCountry = strtoupper(trim($data['billingCountry']));
        if (!in_array($billingCountry, explode(' ', self::COUNTRY_CODES), true)) return response()->json(['message' => 'Select a valid billing country.'], 422);
        $ipCountry = $this->ipCountry($request);
        if ($ipCountry && $ipCountry !== $billingCountry) return response()->json(['message' => 'Your billing country does not match the country detected for this connection. Please use your actual billing country or contact us for help.'], 422);
        $originalUsdAmount = $this->amount($data);
        if ($originalUsdAmount instanceof JsonResponse) return $originalUsdAmount;
        if ($billingCountry !== 'IN') return ['currency' => 'USD', 'gatewayAmount' => $originalUsdAmount * 100, 'originalUsdAmount' => (float) $originalUsdAmount, 'exchangeRate' => null, 'markupPercent' => 0, 'finalInrAmount' => null, 'billingCountry' => $billingCountry, 'ipCountry' => $ipCountry];
        $exchangeRate = $this->usdToInrRate();
        if (!$exchangeRate) return response()->json(['message' => 'The INR exchange rate is temporarily unavailable. Please try again shortly; no payment has been created.'], 503);
        $markupPercent = $this->conversionMarkup();
        $finalInrAmount = round($originalUsdAmount * $exchangeRate * (1 + ($markupPercent / 100)), 2);
        return ['currency' => 'INR', 'gatewayAmount' => (int) round($finalInrAmount * 100), 'originalUsdAmount' => (float) $originalUsdAmount, 'exchangeRate' => $exchangeRate, 'markupPercent' => $markupPercent, 'finalInrAmount' => $finalInrAmount, 'billingCountry' => $billingCountry, 'ipCountry' => $ipCountry];
    }

    private function pricingResponse(array $pricing): array
    {
        return ['originalUsdAmount' => $pricing['originalUsdAmount'], 'exchangeRate' => $pricing['exchangeRate'], 'conversionMarkupPercent' => $pricing['markupPercent'], 'finalInrAmount' => $pricing['finalInrAmount'], 'currency' => $pricing['currency']];
    }

    private function paymentRow(string $gateway, string $orderId, array $data, array $pricing): array
    {
        return [
            'gateway' => $gateway, 'gateway_order_id' => $orderId, 'package' => $data['package'], 'tier' => $data['tier'],
            // Preserve the historical USD value used by the PayPal capture validator.
            'amount_minor' => (int) $pricing['originalUsdAmount'], 'currency' => $pricing['currency'],
            'original_amount_usd' => $pricing['originalUsdAmount'], 'exchange_rate' => $pricing['exchangeRate'], 'conversion_markup_percent' => $pricing['markupPercent'], 'final_amount_inr' => $pricing['finalInrAmount'],
            'billing_country_code' => $pricing['billingCountry'], 'ip_country_code' => $pricing['ipCountry'],
            'customer_name' => $data['name'], 'customer_email' => $data['email'], 'comments' => $data['comments'] ?? null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function conversionMarkup(): float
    {
        return max(0, min(100, (float) config('services.payments.usd_inr_markup_percent', 3)));
    }

    private function usdToInrRate(): ?float
    {
        return Cache::remember('payments:usd-inr-rate', now()->addHours((int) config('services.payments.rate_cache_hours', 6)), function (): ?float {
            try {
                $response = Http::timeout(5)->acceptJson()->get((string) config('services.payments.exchange_rate_url'));
                $rate = $response->json('rates.INR');
                return $response->successful() && is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null;
            } catch (Throwable $error) {
                Log::warning('Unable to retrieve USD to INR exchange rate.', ['exception' => $error->getMessage()]);
                return null;
            }
        });
    }

    private function ipCountry(Request $request): ?string
    {
        $cloudflareCountry = strtoupper((string) $request->header('CF-IPCountry'));
        if (in_array($cloudflareCountry, explode(' ', self::COUNTRY_CODES), true)) return $cloudflareCountry;
        $ip = $this->clientIp($request);
        if (!$ip || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return null;
        return Cache::remember('payments:ip-country:'.hash('sha256', $ip), now()->addHours(24), function () use ($ip): ?string {
            try {
                $url = str_replace('{ip}', rawurlencode($ip), (string) config('services.payments.geoip_url'));
                $response = Http::timeout(4)->get($url);
                $country = strtoupper(trim($response->body()));
                return $response->successful() && in_array($country, explode(' ', self::COUNTRY_CODES), true) ? $country : null;
            } catch (Throwable $error) {
                Log::warning('Unable to detect payment visitor country.', ['exception' => $error->getMessage()]);
                return null;
            }
        });
    }

    private function clientIp(Request $request): ?string
    {
        foreach ([(string) $request->header('CF-Connecting-IP'), trim(explode(',', (string) $request->header('X-Forwarded-For'))[0] ?? ''), (string) $request->ip()] as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        return null;
    }

    private function markFailed(object $payment, string $reason, mixed $payload = null): void
    {
        $updated = DB::table('package_payments')->where('id', $payment->id)->where('status', 'pending')->update(['status' => 'failed', 'gateway_payload' => json_encode(['reason' => $reason, 'payload' => $payload]), 'updated_at' => now()]);
        if ($updated) $this->sendPaymentEmail($payment, 'failed', null, $reason);
    }

    private function paypalCaptureFailureReason($response, ?array $capture, string $expected): string
    {
        $details = array_filter(['HTTP '.$response->status(), 'order_status='.$response->json('status'), 'paypal_error='.$response->json('name'), 'paypal_message='.$response->json('message'), 'debug_id='.$response->json('debug_id'), 'capture_status='.($capture['status'] ?? 'missing'), 'capture_amount='.($capture['amount']['value'] ?? 'missing'), 'expected_amount='.$expected], static fn ($value): bool => !str_ends_with((string) $value, '='));
        return 'PayPal capture could not be confirmed. '.implode('; ', $details);
    }

    private function displayPaymentAmount(object $payment): string
    {
        if ($payment->currency === 'INR' && $payment->final_amount_inr !== null) return '₹'.number_format((float) $payment->final_amount_inr, 2).' INR';
        return '$'.number_format((float) ($payment->original_amount_usd ?? $payment->amount_minor), 2).' USD';
    }

    private function sendPaymentEmail(object $payment, string $status, ?string $transactionId = null, ?string $reason = null): void
    {
        $amount = $this->displayPaymentAmount($payment);
        $isPaid = $status === 'paid';
        $subject = $isPaid ? 'Payment received: '.$payment->tier : 'Payment not completed: '.$payment->tier;
        $conversionDetail = $payment->currency === 'INR' && $payment->exchange_rate ? 'Conversion: $'.number_format((float) $payment->original_amount_usd, 2).' USD × '.number_format((float) $payment->exchange_rate, 4).' plus '.number_format((float) $payment->conversion_markup_percent, 2).'% markup.' : null;
        $adminMessage = implode("\n", array_filter([$isPaid ? 'A package payment was completed on the Sansoft website.' : 'A package checkout was not completed on the Sansoft website.', '', 'Customer: '.$payment->customer_name, 'Email: '.$payment->customer_email, 'Billing country: '.($payment->billing_country_code ?? 'Not recorded'), 'Package: '.$payment->package.' — '.$payment->tier, 'Amount: '.$amount, $conversionDetail, 'Gateway: '.ucfirst($payment->gateway), 'Order ID: '.$payment->gateway_order_id, $payment->comments ? 'Comments: '.$payment->comments : null, $transactionId ? 'Payment ID: '.$transactionId : null, $reason ? 'Reason: '.$reason : null]));
        $customerMessage = $isPaid ? "Hi {$payment->customer_name},\n\nThank you. We have received your payment of {$amount} for the {$payment->tier} {$payment->package} package. Our team will contact you shortly with the next steps.\n\nOrder reference: {$payment->gateway_order_id}\n\nRegards,\nSansoft Web Technologies\nsales@sansoftonline.com" : "Hi {$payment->customer_name},\n\nYour payment for the {$payment->tier} {$payment->package} package was not completed, and no confirmed payment has been recorded by Sansoft. You can try checkout again or contact us at sales@sansoftonline.com for help.\n\nOrder reference: {$payment->gateway_order_id}\n\nRegards,\nSansoft Web Technologies\nsales@sansoftonline.com";
        try {
            Mail::raw($adminMessage, function ($mail) use ($subject): void { $mail->to('sales@sansoftonline.com')->subject($subject); });
            Mail::raw($customerMessage, function ($mail) use ($payment, $subject): void { $mail->to($payment->customer_email, $payment->customer_name)->subject($subject); });
        } catch (Throwable $error) {
            Log::error('Unable to send package payment notification emails.', ['payment_id' => $payment->id, 'exception' => $error->getMessage()]);
        }
    }

    private function paypalToken(): ?string
    {
        $client = config('services.paypal.client_id');
        $secret = config('services.paypal.secret');
        if (!$client || !$secret) return null;
        $response = Http::asForm()->withBasicAuth($client, $secret)->post(rtrim(config('services.paypal.base_url'), '/').'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        return $response->successful() ? $response->json('access_token') : null;
    }
}
