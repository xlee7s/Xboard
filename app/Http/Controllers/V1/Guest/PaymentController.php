<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        try {
            $paymentService = new PaymentService($method, null, $uuid);
            $verify = $paymentService->notify($request->input());
            if (!$verify) {
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            if (($verify['ignore'] ?? false) === true) {
                return $verify['custom_result'] ?? 'success';
            }
            HookManager::call('payment.notify.verified', $verify);
            if (!$this->handle($verify['trade_no'], $verify['callback_no'], $verify['amount'] ?? null, $method, $uuid)) {
                return $this->fail([400, 'handle error']);
            }
            return (isset($verify['custom_result']) ? $verify['custom_result'] : 'success');
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function handle($tradeNo, $callbackNo, $amount = null, $method = null, $uuid = null)
    {
        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            Log::warning('Payment callback order not found', ['trade_no' => $tradeNo]);
            return false;
        }
        $payment = $order->payment_id ? Payment::find($order->payment_id) : null;
        if ($method === 'EPay' || $payment?->payment === 'EPay') {
            if (!$payment || $payment->payment !== 'EPay' || $method !== 'EPay'
                || (string) $payment->uuid !== (string) $uuid || !is_int($amount) || $amount <= 0) {
                Log::warning('EPay callback payment mismatch', ['trade_no' => $tradeNo]);
                return false;
            }
        }
        if ($amount !== null) {
            $expectedAmount = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
            if (!is_int($amount) || $amount !== $expectedAmount) {
                Log::warning('Payment callback amount mismatch', [
                    'trade_no' => $tradeNo,
                    'expected_amount' => $expectedAmount,
                    'callback_amount' => $amount
                ]);
                return false;
            }
        }
        if ($order->status !== Order::STATUS_PENDING)
            return true;
        $orderService = new OrderService($order);
        if (!$orderService->paid($callbackNo)) {
            return false;
        }

        HookManager::call('payment.notify.success', $order);
        return true;
    }
}
