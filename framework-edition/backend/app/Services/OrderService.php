<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SystemLog;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderService
{
    public function createOrder(array $data, ?string $ip): Order
    {
        $orderRef = $data['order_ref'] ?? ('NOMU-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)));

        // Pack types and prices are derived strictly from the server catalog.
        $canonicalPacks = [
            'pack4'    => 4,
            'pack12'   => 12,
            'trialbox' => 4,
        ];
        $canonicalFlavors = ['vetiver', 'chamomile', 'grapefruit', 'lemongrass'];

        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $calculatedBottles = 0;
        $calculatedGross = 0.0;
        foreach ($items as &$it) {
            $qty = (int)($it['quantity'] ?? 0);
            $packKey = strtolower(trim((string)($it['packKey'] ?? $it['pack_key'] ?? '')));
            if (!isset($canonicalPacks[$packKey]) || $qty < 1 || $qty > 500) {
                throw new \InvalidArgumentException('Orders require valid packs of at least four bottles (₹160).');
            }
            if ($packKey === 'trialbox') {
                $submittedFlavors = is_array($it['flavors'] ?? null) ? $it['flavors'] : [];
                $normFlavors = array_map(fn($f) => is_string($f) ? strtolower(trim($f)) : '', $submittedFlavors);
                $sortedSubmitted = array_values(array_unique(array_filter($normFlavors, fn($f) => $f !== '')));
                $sortedCanonical = $canonicalFlavors;
                sort($sortedSubmitted);
                sort($sortedCanonical);
                if (count($submittedFlavors) !== 4 || $sortedSubmitted !== $sortedCanonical) {
                    throw new \InvalidArgumentException('Trial boxes must contain one bottle of each flavour.');
                }
                $it['packKey'] = 'trialBox';
                $it['flavors'] = $canonicalFlavors;
                $it['flavor'] = 'Trial Box (1x Vetiver, 1x Chamomile, 1x Grapefruit, 1x Lemongrass)';
                $it['pack'] = 'TRIAL BOX · ₹160';
            } else {
                $it['packKey'] = $packKey;
                $it['flavor'] = strip_tags(trim((string)($it['flavor'] ?? 'NOMU Botanical Blend')));
                $it['pack'] = $packKey === 'pack12' ? '12-PACK PANTRY BOX · ₹480' : '4-PACK RITUAL BOX · ₹160';
            }
            $bottlesPerPack = $canonicalPacks[$packKey];
            $lineBottles = $qty * $bottlesPerPack;
            $linePrice = (float)($lineBottles * 40.0);

            $it['quantity'] = $qty;
            $it['bottles'] = $lineBottles;
            $it['bottlesPerPack'] = $bottlesPerPack;
            $it['price'] = $linePrice;

            $calculatedBottles += $lineBottles;
            $calculatedGross += $linePrice;
        }
        unset($it);

        if ($calculatedBottles < 4 || $calculatedGross < 160.0) {
            throw new \InvalidArgumentException('Minimum order quantity is 4 bottles (₹160).');
        }

        $totalBottles = $calculatedBottles;
        $grossTotal = (float)($totalBottles * 40.0);
        $totalAmount = $grossTotal;

        $order = Order::create([
            'order_ref' => $orderRef,
            'customer_name' => strip_tags(trim($data['customer_name'])),
            'customer_phone' => preg_replace('/\D/', '', $data['customer_phone']),
            'customer_email' => filter_var(trim($data['customer_email']), FILTER_SANITIZE_EMAIL),
            'delivery_address' => htmlspecialchars(trim($data['delivery_address']), ENT_QUOTES, 'UTF-8'),
            'notes' => isset($data['notes']) ? htmlspecialchars(trim($data['notes']), ENT_QUOTES, 'UTF-8') : null,
            'items_json' => $items,
            'total_bottles' => $totalBottles,
            'total_amount' => $totalAmount,
            'status' => 'pending',
            'ip_address' => $ip
        ]);

        SystemLog::log('INFO', 'ORDER_CREATED', "New ritual order registered: {$orderRef} from {$order->customer_name}", [
            'order_id' => $order->id,
            'order_ref' => $orderRef,
            'amount' => $order->total_amount,
            'bottles' => $order->total_bottles
        ]);

        return $order;
    }

    public function updateStatus(Order $order, string $newStatus): Order
    {
        $oldStatus = $order->status;
        $order->status = $newStatus;
        $order->save();

        SystemLog::log('NOTICE', 'ORDER_STATUS_CHANGED', "Order {$order->order_ref} status updated from {$oldStatus} to {$newStatus}", [
            'order_id' => $order->id,
            'old' => $oldStatus,
            'new' => $newStatus
        ]);

        return $order;
    }

    public function exportCsv($query): StreamedResponse
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="nomu_orders_' . date('Y-m-d_His') . '.csv"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0'
        ];

        return response()->stream(function () use ($query) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Order Ref', 'Date', 'Customer Name', 'Phone', 'Email', 'Bottles', 'Total Amount (INR)', 'Status', 'Address', 'Notes']);
            
            $sanitize = function ($val) {
                if (is_string($val) && strlen($val) > 0 && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"])) {
                    return "'" . $val;
                }
                return $val;
            };

            $query->chunk(100, function ($orders) use ($file, $sanitize) {
                foreach ($orders as $o) {
                    fputcsv($file, [
                        $sanitize($o->order_ref),
                        $o->created_at->toDateTimeString(),
                        $sanitize($o->customer_name),
                        $sanitize($o->customer_phone),
                        $sanitize($o->customer_email),
                        $o->total_bottles,
                        $o->total_amount,
                        $sanitize($o->status),
                        $sanitize($o->delivery_address),
                        $sanitize($o->notes ?? '')
                    ]);
                }
            });

            fclose($file);
        }, 200, $headers);
    }
}
