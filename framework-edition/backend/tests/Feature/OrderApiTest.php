<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;

class OrderApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_submit_ritual_box_order(): void
    {
        $payload = [
            'customer_name' => 'Meera Raman',
            'customer_phone' => '9840012345',
            'customer_email' => 'meera@example.com',
            'delivery_address' => 'Flat 4B, Harrington Rd, Chetpet, Chennai 600031',
            'notes' => 'Afternoon dispatch',
            'total_bottles' => 4,
            'total_amount' => 160,
            'items' => [
                ['flavor' => 'Vetiver', 'pack' => '4-PACK RITUAL BOX · ₹160', 'packKey' => 'pack4', 'quantity' => 1]
            ]
        ];

        $response = $this->postJson('/api/orders', $payload);

        $response->assertStatus(201)
                 ->assertJsonStructure(['status', 'message', 'order_ref', 'order_id']);

        $this->assertDatabaseHas('orders', [
            'customer_name' => 'Meera Raman',
            'customer_phone' => '9840012345',
            'total_bottles' => 4,
            'total_amount' => 160,
            'status' => 'pending'
        ]);
    }

    public function test_can_submit_trial_box_order(): void
    {
        $payload = [
            'customer_name' => 'Arjun Nair',
            'customer_phone' => '9840098765',
            'customer_email' => 'arjun@example.com',
            'delivery_address' => '21 Cathedral Rd, Gopalapuram, Chennai 600086',
            'items' => [
                [
                    'flavor' => 'Trial Box (1x Vetiver, 1x Chamomile, 1x Grapefruit, 1x Lemongrass)',
                    'pack' => 'TRIAL BOX · ₹160',
                    'packKey' => 'trialBox',
                    'flavors' => ['vetiver', 'chamomile', 'grapefruit', 'lemongrass'],
                    'quantity' => 1
                ]
            ]
        ];

        $response = $this->postJson('/api/orders', $payload);

        $response->assertStatus(201);
        $this->assertDatabaseHas('orders', [
            'customer_phone' => '9840098765',
            'total_bottles' => 4,
            'total_amount' => 160
        ]);
    }

    public function test_rejects_single_bottle_order(): void
    {
        $payload = [
            'customer_name' => 'Single Bottle Attempt',
            'customer_phone' => '9840012345',
            'customer_email' => 'test@example.com',
            'delivery_address' => 'Chennai 600001',
            'items' => [
                ['flavor' => 'Vetiver', 'pack' => 'SINGLE BOTTLE · ₹40', 'packKey' => 'single', 'quantity' => 1]
            ]
        ];

        $response = $this->postJson('/api/orders', $payload);

        $response->assertStatus(422);
    }

    public function test_rejects_invalid_trial_box_flavors(): void
    {
        $payload = [
            'customer_name' => 'Incomplete Trial Box',
            'customer_phone' => '9840012345',
            'customer_email' => 'test@example.com',
            'delivery_address' => 'Chennai 600001',
            'items' => [
                [
                    'packKey' => 'trialBox',
                    'flavors' => ['vetiver', 'vetiver', 'chamomile', 'grapefruit'],
                    'quantity' => 1
                ]
            ]
        ];

        $response = $this->postJson('/api/orders', $payload);

        $response->assertStatus(422);
    }

    public function test_rejects_invalid_phone_number(): void
    {
        $payload = [
            'customer_name' => 'Invalid Phone Test',
            'customer_phone' => '12345', // Invalid format
            'customer_email' => 'test@example.com',
            'delivery_address' => 'Chennai',
            'items' => [['flavor' => 'Vetiver', 'packKey' => 'pack4', 'quantity' => 1]]
        ];

        $response = $this->postJson('/api/orders', $payload);

        $response->assertStatus(422)
                 ->assertJsonValidationErrors(['customer_phone']);
    }

    public function test_rejects_honeypot_bot_submission(): void
    {
        $payload = [
            'customer_name' => 'Spam Bot',
            'customer_phone' => '9840012345',
            'customer_email' => 'bot@spam.com',
            'delivery_address' => 'Spam Address',
            'items' => [['flavor' => 'Vetiver', 'packKey' => 'pack4', 'quantity' => 1]],
            '_hp_security_check' => 'I am a spambot'
        ];

        $response = $this->postJson('/api/orders', $payload);

        $response->assertStatus(422);
    }
}
