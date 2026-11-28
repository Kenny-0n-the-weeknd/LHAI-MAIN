<?php
/**
 * LHAI Stripe Credit Checkout
 * Creates a one-time Stripe payment session for credit purchases
 * Uses mode: 'payment' instead of 'subscription'
 */

require_once 'config.php';

// Helper function to make Stripe API calls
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
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($error) {
        throw new Exception("cURL error: " . $error);
    }
    
    $result = json_decode($response, true);
    
    if ($httpCode >= 400) {
        $errorMsg = $result['error']['message'] ?? 'Unknown Stripe error';
        throw new Exception("Stripe API error: " . $errorMsg);
    }
    
    return $result;
}

// Get parameters
$userId = $_GET['user_id'] ?? $_POST['user_id'] ?? null;
$userEmail = $_GET['email'] ?? $_POST['email'] ?? null;
$userName = $_GET['username'] ?? $_POST['username'] ?? null;
$amountUsd = (float)($_GET['amount'] ?? $_POST['amount'] ?? 0);
$credits = (int)($_GET['credits'] ?? $_POST['credits'] ?? 0);
$bonusCredits = (int)($_GET['bonus'] ?? $_POST['bonus'] ?? 0);
$packageId = $_GET['package_id'] ?? $_POST['package_id'] ?? 'custom';
$packageName = $_GET['package_name'] ?? $_POST['package_name'] ?? '';

lhai_log("Credit Checkout: Received request - userId: $userId, email: $userEmail, amount: $amountUsd, credits: $credits, bonus: $bonusCredits, packageId: $packageId");

// Validate required parameters
if (!$userId || !$userEmail) {
    lhai_log("Credit Checkout: Missing user_id or email", 'ERROR');
    header('Location: ' . LITTLEHAVEN_URL . '/shop.html?error=auth_required');
    exit;
}

if ($amountUsd < 1 || $credits < 1) {
    lhai_log("Credit Checkout: Invalid amount ($amountUsd) or credits ($credits)", 'ERROR');
    header('Location: ' . LITTLEHAVEN_URL . '/shop.html?error=invalid_amount');
    exit;
}

// Verify user exists in database
try {
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT id, email, username FROM users WHERE id = ? AND email = ?");
    $stmt->execute([$userId, $userEmail]);
    $user = $stmt->fetch();
    
    if (!$user) {
        lhai_log("Credit Checkout: User not found - id: $userId, email: $userEmail", 'ERROR');
        header('Location: ' . LITTLEHAVEN_URL . '/shop.html?error=auth_required');
        exit;
    }
    $userName = $user['username'];
    lhai_log("Credit Checkout: User verified - {$user['username']} (ID: {$user['id']})");
} catch (Exception $e) {
    lhai_log("Credit Checkout: Error verifying user: " . $e->getMessage(), 'ERROR');
    header('Location: ' . LITTLEHAVEN_URL . '/shop.html?error=server_error');
    exit;
}

try {
    $pdo = getDB();
    
    // Check if user already has a Stripe customer ID
    $stmt = $pdo->prepare("SELECT stripe_customer_id FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $userData = $stmt->fetch();
    $customerId = $userData['stripe_customer_id'] ?? null;
    
    // Create Stripe customer if needed
    if (!$customerId) {
        lhai_log("Credit Checkout: Creating new Stripe customer for user $userId");
        $customer = stripeRequest('customers', [
            'email' => $userEmail,
            'metadata[user_id]' => $userId,
            'metadata[source]' => 'littlehavenai'
        ]);
        $customerId = $customer['id'];
        
        // Save customer ID to database
        $stmt = $pdo->prepare("UPDATE users SET stripe_customer_id = ? WHERE id = ?");
        $stmt->execute([$customerId, $userId]);
        lhai_log("Credit Checkout: Stripe customer created: $customerId");
    }
    
    // Build product description
    $description = $credits . ' credits';
    if ($bonusCredits > 0) {
        $description .= " (includes {$bonusCredits} bonus)";
    }
    
    $productName = $packageName ? $packageName . ' - ' . $credits . ' Credits' : $credits . ' Credits - LittleHaven AI';
    
    // Create checkout session for one-time payment
    $sessionData = [
        'customer' => $customerId,
        'payment_method_types[0]' => 'card',
        'line_items[0][price_data][currency]' => 'usd',
        'line_items[0][price_data][product_data][name]' => $productName,
        'line_items[0][price_data][product_data][description]' => $description,
        'line_items[0][price_data][unit_amount]' => (int)round($amountUsd * 100),
        'line_items[0][quantity]' => 1,
        'mode' => 'payment',
        'success_url' => LHAI_BASE_URL . '/success.php?session_id={CHECKOUT_SESSION_ID}&type=credits',
        'cancel_url' => LITTLEHAVEN_URL . '/shop.html?credits_cancelled=1',
        'metadata[type]' => 'credit_purchase',
        'metadata[user_id]' => (string)$userId,
        'metadata[credits]' => (string)$credits,
        'metadata[bonus_credits]' => (string)$bonusCredits,
        'metadata[package_id]' => (string)$packageId,
        'metadata[amount_usd]' => (string)$amountUsd,
        'metadata[source]' => 'littlehavenai',
        'allow_promotion_codes' => 'true'
    ];
    
    $session = stripeRequest('checkout/sessions', $sessionData);
    
    lhai_log("Credit Checkout: Session created for user $userId - $credits credits at \$$amountUsd (session: {$session['id']})", 'SUCCESS');
    
    // Redirect to Stripe Checkout
    header('Location: ' . $session['url']);
    exit;
    
} catch (Exception $e) {
    lhai_log("Credit Checkout error: " . $e->getMessage(), 'ERROR');
    
    // Show error page
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Payment Error - LittleHavenAI</title>
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body { 
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                background: linear-gradient(135deg, #0a0a0f 0%, #12121a 50%, #0a0a12 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                color: white;
            }
            .error-box {
                background: rgba(255,255,255,0.03);
                border: 1px solid rgba(255,255,255,0.08);
                border-radius: 24px;
                padding: 48px;
                text-align: center;
                max-width: 500px;
                width: 90%;
            }
            .icon { width: 80px; height: 80px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 24px; font-size: 36px; background: linear-gradient(135deg, #ef4444, #dc2626); }
            h1 { color: #ff6b6b; margin-bottom: 12px; font-size: 24px; }
            p { color: rgba(255,255,255,0.6); margin-bottom: 24px; line-height: 1.6; }
            a {
                display: inline-flex;
                align-items: center;
                gap: 10px;
                padding: 16px 32px;
                background: linear-gradient(135deg, #a855f7, #6366f1);
                color: white;
                border-radius: 12px;
                text-decoration: none;
                font-weight: 600;
                transition: all 0.3s;
            }
            a:hover { transform: translateY(-2px); box-shadow: 0 10px 30px rgba(168, 85, 247, 0.3); }
        </style>
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    </head>
    <body>
        <div class="error-box">
            <div class="icon"><i class="fas fa-times"></i></div>
            <h1>Payment Error</h1>
            <p>We couldn't set up the payment. Please try again or contact support.</p>
            <a href="<?= LITTLEHAVEN_URL ?>/shop.html">
                <i class="fas fa-arrow-left"></i> Back to Shop
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}
