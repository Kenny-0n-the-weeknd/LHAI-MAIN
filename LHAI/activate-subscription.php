<?php
/**
 * LHAI Activate Subscription
 * Called after successful payment confirmation to update the database
 */

require_once 'config.php';

header('Content-Type: application/json');

// Only allow POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Get JSON input
$input = json_decode(file_get_contents('php://input'), true);

$subscriptionId = $input['subscription_id'] ?? null;
$userId = $input['user_id'] ?? null;
$plan = $input['plan'] ?? 'premium';

if (!$subscriptionId || !$userId) {
    echo json_encode(['error' => 'Missing required parameters']);
    exit;
}

// Validate plan
$plans = PLANS;
if (!isset($plans[$plan])) {
    $plan = 'premium';
}
$selectedPlan = $plans[$plan];

// Helper function for Stripe API calls
function stripeRequest($endpoint, $data = [], $method = 'GET') {
    $ch = curl_init();
    $url = 'https://api.stripe.com/v1/' . $endpoint;
    
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERPWD, STRIPE_SECRET_KEY . ':');
    
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    }
    
    $response = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($response, true);
}

try {
    $pdo = getDB();
    
    // Get subscription from Stripe to verify it's active
    $subscription = stripeRequest('subscriptions/' . $subscriptionId);
    
    if (!$subscription || isset($subscription['error'])) {
        echo json_encode(['error' => 'Subscription not found']);
        exit;
    }
    
    $status = $subscription['status'];
    
    // Check if subscription is active
    if ($status === 'active' || $status === 'trialing') {
        $currentPeriodEnd = date('Y-m-d H:i:s', $subscription['current_period_end']);
        
        // Update user subscription in database - upgrade to premium
        $stmt = $pdo->prepare("
            UPDATE users SET 
                is_premium = 1,
                subscription_tier = ?,
                subscription_expires = ?,
                stripe_subscription_id = ?,
                stripe_customer_id = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $plan,
            $currentPeriodEnd,
            $subscriptionId,
            $subscription['customer'],
            $userId
        ]);
        
        // Generate invoice number
        $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(md5($userId . time()), 0, 6));
        
        // Log payment in crypto_payments table (reusing for all payments)
        try {
            $stmt = $pdo->prepare("
                INSERT INTO crypto_payments (
                    user_id, plan_type, amount_usd, payment_method,
                    invoice_number, status, confirmed_at, expires_at, txid
                ) VALUES (?, ?, ?, 'stripe', ?, 'confirmed', NOW(), ?, ?)
            ");
            $stmt->execute([
                $userId,
                $plan,
                $selectedPlan['price_usd'],
                $invoiceNumber,
                $currentPeriodEnd,
                $subscriptionId
            ]);
        } catch (Exception $e) {
            // Log error but don't fail the activation
            error_log("LHAI Payment log error: " . $e->getMessage());
        }
        
        error_log("LHAI: Subscription activated for user $userId: $plan until $currentPeriodEnd");
        
        echo json_encode([
            'success' => true,
            'subscription_id' => $subscriptionId,
            'plan' => $plan,
            'expires' => $currentPeriodEnd
        ]);
    } else {
        echo json_encode([
            'error' => 'Subscription is not active. Status: ' . $status
        ]);
    }
    
} catch (Exception $e) {
    error_log("LHAI activate-subscription error: " . $e->getMessage());
    echo json_encode(['error' => $e->getMessage()]);
}
