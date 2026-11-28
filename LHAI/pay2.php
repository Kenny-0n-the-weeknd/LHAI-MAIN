<?php
/**
 * LHAI Stripe Checkout - Redirects to Stripe's hosted checkout page
 */

require_once 'config.php';

// Get parameters
$plan = $_GET['plan'] ?? 'premium';
$userId = $_GET['user_id'] ?? null;
$userEmail = $_GET['email'] ?? null;
$userName = $_GET['username'] ?? null;

// Validate plan
$plans = PLANS;
if (!isset($plans[$plan])) {
    header('Location: ' . LITTLEHAVEN_URL . '/payment-select.html?error=invalid_plan');
    exit;
}

$selectedPlan = $plans[$plan];

// Must have user info
if (!$userId || !$userEmail || !$userName) {
    header('Location: ' . LITTLEHAVEN_URL . '/payment-select.html?error=auth_required&plan=' . urlencode($plan));
    exit;
}

// Verify user exists in database
try {
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT id, email, username, stripe_customer_id FROM users WHERE id = ? AND email = ?");
    $stmt->execute([$userId, $userEmail]);
    $user = $stmt->fetch();
    
    if (!$user) {
        header('Location: ' . LITTLEHAVEN_URL . '/login.html?redirect=payment&plan=' . urlencode($plan) . '&error=invalid_user');
        exit;
    }
} catch (Exception $e) {
    error_log("LHAI Pay: Error verifying user: " . $e->getMessage());
    header('Location: ' . LITTLEHAVEN_URL . '/payment-select.html?error=database_error');
    exit;
}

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
    $error = curl_error($ch);
    curl_close($ch);
    
    if ($error) {
        throw new Exception("cURL error: $error");
    }
    
    $result = json_decode($response, true);
    
    if ($httpCode >= 400) {
        throw new Exception($result['error']['message'] ?? 'Stripe API error');
    }
    
    return $result;
}

try {
    // Get or create Stripe customer
    $customerId = $user['stripe_customer_id'] ?? null;
    
    // Always create a new customer for USD subscriptions to avoid currency conflicts
    // (Some users may have existing GBP customers from previous systems)
    $customer = stripeRequest('customers', [
        'email' => $userEmail,
        'name' => $userName,
        'metadata[user_id]' => $userId,
        'metadata[source]' => 'littlehavenai'
    ]);
    $customerId = $customer['id'];
    
    // Save new customer ID
    $stmt = $pdo->prepare("UPDATE users SET stripe_customer_id = ? WHERE id = ?");
    $stmt->execute([$customerId, $userId]);
    
    // Create Stripe Checkout Session
    $session = stripeRequest('checkout/sessions', [
        'customer' => $customerId,
        'mode' => 'subscription',
        'line_items[0][price]' => $selectedPlan['stripe_price_id'],
        'line_items[0][quantity]' => 1,
        'success_url' => LHAI_BASE_URL . '/success.php?session_id={CHECKOUT_SESSION_ID}&user_id=' . $userId . '&plan=' . $plan,
        'cancel_url' => LITTLEHAVEN_URL . '/payment-select.html?plan=' . $plan . '&canceled=1',
        'metadata[user_id]' => $userId,
        'metadata[plan]' => $plan,
        'subscription_data[metadata][user_id]' => $userId,
        'subscription_data[metadata][plan]' => $plan,
        'allow_promotion_codes' => 'true',
        'billing_address_collection' => 'auto',
        'payment_method_types[0]' => 'card'
    ]);
    
    // Redirect to Stripe Checkout
    header('Location: ' . $session['url']);
    exit;
    
} catch (Exception $e) {
    error_log("LHAI Checkout error: " . $e->getMessage());
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout Error - LittleHavenAI</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #0a0a0f 0%, #12121a 50%, #0a0a12 100%);
            min-height: 100vh;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .error-card {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(239, 68, 68, 0.3);
            border-radius: 20px;
            padding: 40px;
            max-width: 400px;
            text-align: center;
        }
        .error-icon {
            width: 60px;
            height: 60px;
            background: rgba(239, 68, 68, 0.2);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
            font-size: 24px;
        }
        h1 { font-size: 24px; margin-bottom: 10px; }
        p { color: rgba(255,255,255,0.6); margin-bottom: 20px; font-size: 14px; }
        .error-detail { 
            background: rgba(239, 68, 68, 0.1); 
            padding: 12px; 
            border-radius: 8px; 
            font-size: 12px; 
            color: #ef4444;
            margin-bottom: 20px;
            word-break: break-word;
        }
        .btn {
            display: inline-block;
            padding: 12px 24px;
            background: linear-gradient(135deg, #a855f7, #6366f1);
            color: #fff;
            text-decoration: none;
            border-radius: 10px;
            font-weight: 600;
        }
        .btn:hover { opacity: 0.9; }
    </style>
</head>
<body>
    <div class="error-card">
        <div class="error-icon">⚠️</div>
        <h1>Checkout Error</h1>
        <p>We couldn't start the checkout process. Please try again.</p>
        <div class="error-detail"><?php echo htmlspecialchars($e->getMessage()); ?></div>
        <a href="<?php echo LITTLEHAVEN_URL; ?>/payment-select.html?plan=<?php echo htmlspecialchars($plan); ?>" class="btn">Try Again</a>
    </div>
</body>
</html>
<?php
    exit;
}
