<?php
/**
 * LHAI Stripe Checkout Session Creator
 * Creates a Stripe checkout session and redirects the user
 * Uses cURL instead of Stripe PHP SDK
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
$plan = $_GET['plan'] ?? $_POST['plan'] ?? 'premium';
$userId = $_GET['user_id'] ?? $_POST['user_id'] ?? null;
$userEmail = $_GET['email'] ?? $_POST['email'] ?? null;
$userName = $_GET['username'] ?? $_POST['username'] ?? null;

// Validate plan
$plans = PLANS;
if (!isset($plans[$plan])) {
    header('Location: ' . LITTLEHAVEN_URL . '/payment-select.html?error=invalid_plan');
    exit;
}

$selectedPlan = $plans[$plan];

// Verify user exists in database if we have user info
if ($userId && $userEmail) {
    try {
        $pdo = getDB();
        $stmt = $pdo->prepare("SELECT id, email, username FROM users WHERE id = ? AND email = ?");
        $stmt->execute([$userId, $userEmail]);
        $user = $stmt->fetch();
        
        if ($user) {
            $userName = $user['username'];
        } else {
            $userId = null;
            $userEmail = null;
        }
    } catch (Exception $e) {
        error_log("LHAI Checkout: Error verifying user: " . $e->getMessage());
    }
}

if (!$userId || !$userEmail) {
    // Redirect back to payment select with error
    header('Location: ' . LITTLEHAVEN_URL . '/payment-select.html?error=auth_required&plan=' . urlencode($plan));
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
        $customer = stripeRequest('customers', [
            'email' => $userEmail,
            'metadata[user_id]' => $userId,
            'metadata[source]' => 'littlehavenai'
        ]);
        $customerId = $customer['id'];
        
        // Save customer ID to database
        $stmt = $pdo->prepare("UPDATE users SET stripe_customer_id = ? WHERE id = ?");
        $stmt->execute([$customerId, $userId]);
    }
    
    // Create checkout session
    $sessionData = [
        'customer' => $customerId,
        'payment_method_types[0]' => 'card',
        'line_items[0][price]' => $selectedPlan['stripe_price_id'],
        'line_items[0][quantity]' => 1,
        'mode' => 'subscription',
        'success_url' => LHAI_BASE_URL . '/success.php?session_id={CHECKOUT_SESSION_ID}',
        'cancel_url' => LHAI_BASE_URL . '/cancel.php?plan=' . urlencode($plan),
        'metadata[user_id]' => $userId,
        'metadata[plan]' => $plan,
        'metadata[source]' => 'littlehavenai',
        'subscription_data[metadata][user_id]' => $userId,
        'subscription_data[metadata][plan]' => $plan,
        'allow_promotion_codes' => 'true'
    ];
    
    $session = stripeRequest('checkout/sessions', $sessionData);
    
    // Redirect to Stripe Checkout
    header('Location: ' . $session['url']);
    exit;
    
} catch (Exception $e) {
    error_log("LHAI Checkout error: " . $e->getMessage());
    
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
                background: linear-gradient(180deg, #1a1a2e 0%, #0a0a0f 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                color: #fff;
            }
            .error-box {
                background: rgba(255, 255, 255, 0.05);
                border: 1px solid rgba(255, 255, 255, 0.1);
                border-radius: 16px;
                padding: 40px;
                max-width: 400px;
                text-align: center;
            }
            .error-icon {
                font-size: 48px;
                margin-bottom: 20px;
            }
            h1 { font-size: 24px; margin-bottom: 15px; }
            p { color: rgba(255, 255, 255, 0.7); margin-bottom: 25px; line-height: 1.6; }
            .btn {
                display: inline-block;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: #fff;
                text-decoration: none;
                padding: 12px 30px;
                border-radius: 8px;
                font-weight: 600;
                transition: transform 0.2s, box-shadow 0.2s;
            }
            .btn:hover {
                transform: translateY(-2px);
                box-shadow: 0 5px 20px rgba(102, 126, 234, 0.4);
            }
        </style>
    </head>
    <body>
        <div class="error-box">
            <div class="error-icon">⚠️</div>
            <h1>Payment Error</h1>
            <p>We encountered an issue setting up your payment. Please try again or contact support if the problem persists.</p>
            <a href="<?php echo LITTLEHAVEN_URL; ?>/payment-select.html" class="btn">Try Again</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}
