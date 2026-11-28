<?php
/**
 * LHAI Create Subscription API
 * Creates a Stripe subscription using the provided payment method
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

$paymentMethodId = $input['payment_method_id'] ?? null;
$plan = $input['plan'] ?? 'premium';
$userId = $input['user_id'] ?? null;
$email = $input['email'] ?? null;

if (!$paymentMethodId || !$userId || !$email) {
    echo json_encode(['error' => 'Missing required parameters']);
    exit;
}

// Validate plan
$plans = PLANS;
if (!isset($plans[$plan])) {
    echo json_encode(['error' => 'Invalid plan']);
    exit;
}

$selectedPlan = $plans[$plan];

// Helper function for Stripe API calls
function stripeRequest($endpoint, $data = [], $method = 'POST') {
    $ch = curl_init();
    $url = 'https://api.stripe.com/v1/' . $endpoint;
    
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERPWD, STRIPE_SECRET_KEY . ':');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
    
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    $result = json_decode($response, true);
    
    if ($httpCode >= 400) {
        throw new Exception($result['error']['message'] ?? 'Stripe API error');
    }
    
    return $result;
}

try {
    $pdo = getDB();
    
    // Check if user already has a Stripe customer ID
    $stmt = $pdo->prepare("SELECT stripe_customer_id, stripe_subscription_id FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $userData = $stmt->fetch();
    
    $customerId = $userData['stripe_customer_id'] ?? null;
    
    // Check if user already has an active subscription
    if (!empty($userData['stripe_subscription_id'])) {
        echo json_encode(['error' => 'You already have an active subscription. Please cancel it first.']);
        exit;
    }
    
    // Create or get Stripe customer
    if (!$customerId) {
        $customer = stripeRequest('customers', [
            'email' => $email,
            'metadata[user_id]' => $userId,
            'metadata[source]' => 'littlehavenai'
        ]);
        $customerId = $customer['id'];
        
        // Save customer ID
        $stmt = $pdo->prepare("UPDATE users SET stripe_customer_id = ? WHERE id = ?");
        $stmt->execute([$customerId, $userId]);
    }
    
    // Attach payment method to customer
    stripeRequest('payment_methods/' . $paymentMethodId . '/attach', [
        'customer' => $customerId
    ]);
    
    // Set as default payment method
    stripeRequest('customers/' . $customerId, [
        'invoice_settings[default_payment_method]' => $paymentMethodId
    ]);
    
    // Create subscription with automatic payment
    $subscription = stripeRequest('subscriptions', [
        'customer' => $customerId,
        'items[0][price]' => $selectedPlan['stripe_price_id'],
        'default_payment_method' => $paymentMethodId,
        'payment_behavior' => 'default_incomplete',
        'payment_settings[save_default_payment_method]' => 'on_subscription',
        'payment_settings[payment_method_types][0]' => 'card',
        'expand[0]' => 'latest_invoice.payment_intent',
        'metadata[user_id]' => $userId,
        'metadata[plan]' => $plan
    ]);
    
    $subscriptionId = $subscription['id'];
    $status = $subscription['status'];
    
    // Check payment intent status
    $paymentIntent = $subscription['latest_invoice']['payment_intent'] ?? null;
    
    if ($paymentIntent) {
        $piStatus = $paymentIntent['status'];
        
        // If payment intent is not succeeded, return client_secret for frontend to confirm
        if ($piStatus !== 'succeeded') {
            echo json_encode([
                'requires_action' => true,
                'client_secret' => $paymentIntent['client_secret'],
                'subscription_id' => $subscriptionId,
                'status' => $piStatus
            ]);
            exit;
        }
    }
    
    // If we get here, payment succeeded
    if ($status === 'active' || $status === 'trialing') {
        // Get subscription details for expiry
        $currentPeriodEnd = date('Y-m-d H:i:s', $subscription['current_period_end']);
        $customerId = $subscription['customer'] ?? null;
        
        // Update user subscription in database - use correct column names
        $stmt = $pdo->prepare("
            UPDATE users SET 
                is_premium = 1,
                subscription_tier = ?,
                subscription_expires = ?,
                stripe_subscription_id = ?,
                stripe_customer_id = ?
            WHERE id = ?
        ");
        $stmt->execute([$plan, $currentPeriodEnd, $subscriptionId, $customerId, $userId]);
        
        // Generate invoice number
        $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(md5($userId . time()), 0, 6));
        
        // Log payment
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
        
        error_log("LHAI: Subscription created for user $userId: $plan until $currentPeriodEnd");
        
        echo json_encode([
            'success' => true,
            'subscription_id' => $subscriptionId,
            'plan' => $plan
        ]);
    } else {
        // Subscription not active yet, might be pending
        echo json_encode([
            'success' => true,
            'subscription_id' => $subscriptionId,
            'status' => $status
        ]);
    }
    
} catch (Exception $e) {
    error_log("LHAI create-subscription error: " . $e->getMessage());
    echo json_encode(['error' => $e->getMessage()]);
}
