<?php
/**
 * LHAI Stripe Checkout - Shows payment UI then redirects to Stripe's hosted checkout
 */

require_once 'config.php';

// Get parameters (check both GET and POST so hidden form fields survive the submit)
$plan      = $_GET['plan']     ?? 'premium';
$userId    = $_GET['user_id']  ?? null;
$userEmail = $_GET['email']    ?? null;
$userName  = $_GET['username'] ?? null;
$billing   = (($_POST['billing'] ?? $_GET['billing'] ?? 'monthly') === 'yearly') ? 'yearly' : 'monthly';
$_rawCurr  = $_POST['currency'] ?? $_GET['currency'] ?? 'usd';
$currency  = in_array($_rawCurr, ['gbp', 'eur']) ? $_rawCurr : 'usd';

// Currency symbols for display
$currencySymbols = ['usd' => '$', 'gbp' => '£', 'eur' => '€'];
$currencySymbol  = $currencySymbols[$currency];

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

// Handle checkout redirect via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['checkout'])) {
    try {
        // Always create a new customer for USD subscriptions to avoid currency conflicts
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
        
        // Resolve pricing for this billing period + currency
        $unitAmount = $selectedPlan['pricing'][$currency][$billing];
        $interval   = ($billing === 'yearly') ? 'year' : 'month';
        $cancelUrl  = LHAI_BASE_URL . '/pay.php?plan=' . $plan
            . '&user_id=' . $userId
            . '&email=' . urlencode($userEmail)
            . '&username=' . urlencode($userName)
            . '&billing=' . $billing
            . '&currency=' . $currency
            . '&canceled=1';

        // Create Stripe Checkout Session using inline price_data
        $session = stripeRequest('checkout/sessions', [
            'customer' => $customerId,
            'mode' => 'subscription',
            'line_items[0][price_data][currency]' => $currency,
            'line_items[0][price_data][product_data][name]' => $selectedPlan['name'] . ' Plan - LittleHaven AI',
            'line_items[0][price_data][product_data][description]' => implode(', ', array_slice($selectedPlan['features'], 0, 3)),
            'line_items[0][price_data][unit_amount]' => $unitAmount,
            'line_items[0][price_data][recurring][interval]' => $interval,
            'line_items[0][price_data][recurring][interval_count]' => 1,
            'line_items[0][quantity]' => 1,
            'success_url' => LHAI_BASE_URL . '/success.php?session_id={CHECKOUT_SESSION_ID}&user_id=' . $userId . '&plan=' . $plan . '&billing=' . $billing,
            'cancel_url' => $cancelUrl,
            'metadata[user_id]' => $userId,
            'metadata[plan]' => $plan,
            'metadata[billing]' => $billing,
            'metadata[currency]' => $currency,
            'subscription_data[metadata][user_id]' => $userId,
            'subscription_data[metadata][plan]' => $plan,
            'subscription_data[metadata][billing]' => $billing,
            'allow_promotion_codes' => 'true',
            'billing_address_collection' => 'auto',
            'payment_method_types[0]' => 'card'
        ]);
        
        // Redirect to Stripe Checkout
        header('Location: ' . $session['url']);
        exit;
        
    } catch (Exception $e) {
        $checkoutError = $e->getMessage();
    }
}

$canceled = isset($_GET['canceled']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout - LittleHavenAI</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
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
        
        .checkout-container {
            width: 100%;
            max-width: 480px;
        }
        
        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: rgba(255, 255, 255, 0.6);
            text-decoration: none;
            font-size: 14px;
            margin-bottom: 20px;
            transition: color 0.2s;
        }
        
        .back-link:hover {
            color: #fff;
        }
        
        .checkout-card {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 20px;
            padding: 32px;
        }
        
        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 24px;
        }
        
        .logo img {
            width: 48px;
            height: 48px;
            border-radius: 12px;
        }
        
        .logo-text {
            font-size: 20px;
            font-weight: 600;
            background: linear-gradient(135deg, #a855f7, #6366f1);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }
        
        .plan-summary {
            background: rgba(168, 85, 247, 0.1);
            border: 1px solid rgba(168, 85, 247, 0.2);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 24px;
        }
        
        .plan-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
        }
        
        .plan-name {
            font-size: 18px;
            font-weight: 600;
        }
        
        .plan-price {
            font-size: 24px;
            font-weight: 700;
            color: #a855f7;
        }
        
        .plan-price span {
            font-size: 14px;
            font-weight: 400;
            color: rgba(255, 255, 255, 0.5);
        }
        
        .plan-features {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        
        .feature-tag {
            background: rgba(255, 255, 255, 0.05);
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            color: rgba(255, 255, 255, 0.7);
        }
        
        .user-info {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px;
            background: rgba(255, 255, 255, 0.02);
            border-radius: 10px;
            margin-bottom: 24px;
        }
        
        .user-avatar {
            width: 40px;
            height: 40px;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
        }
        
        .user-details {
            flex: 1;
        }
        
        .user-name {
            font-weight: 600;
            font-size: 14px;
        }
        
        .user-email {
            font-size: 12px;
            color: rgba(255, 255, 255, 0.5);
        }
        
        .error-message {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.3);
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 20px;
            color: #fca5a5;
            font-size: 14px;
        }
        
        .canceled-message {
            background: rgba(251, 191, 36, 0.1);
            border: 1px solid rgba(251, 191, 36, 0.3);
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 20px;
            color: #fcd34d;
            font-size: 14px;
        }
        
        .submit-btn {
            width: 100%;
            padding: 16px 24px;
            background: linear-gradient(135deg, #a855f7, #6366f1);
            border: none;
            border-radius: 12px;
            color: #fff;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        
        .submit-btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(168, 85, 247, 0.4);
        }
        
        .submit-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        .submit-btn .spinner {
            width: 20px;
            height: 20px;
            border: 2px solid rgba(255, 255, 255, 0.3);
            border-top-color: #fff;
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        .secure-badge {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 20px;
            color: rgba(255, 255, 255, 0.4);
            font-size: 12px;
        }
        
        .secure-badge i {
            color: #22c55e;
        }
        
        .payment-methods {
            display: flex;
            justify-content: center;
            gap: 12px;
            margin-top: 16px;
            opacity: 0.5;
        }
        
        .payment-methods i {
            font-size: 24px;
        }
        
        .stripe-badge {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin-top: 20px;
            padding-top: 20px;
            border-top: 1px solid rgba(255,255,255,0.1);
            color: rgba(255, 255, 255, 0.4);
            font-size: 12px;
        }
        
        .stripe-badge img {
            height: 20px;
            opacity: 0.6;
        }
    </style>
</head>
<body>
    <div class="checkout-container">
        <a href="<?php echo LITTLEHAVEN_URL; ?>/payment-select.html" class="back-link">
            <i class="fas fa-arrow-left"></i> Back to payment options
        </a>
        
        <div class="checkout-card">
            <div class="logo">
                <img src="<?php echo LITTLEHAVEN_URL; ?>/assets/logo.png" alt="LittleHavenAI" onerror="this.style.display='none'">
                <span class="logo-text">LittleHaven AI</span>
            </div>
            
            <?php
            $dp        = $selectedPlan['display_price'][$currency];
            $isYearly  = $billing === 'yearly';
            $dispPrice = $isYearly ? $dp['yearly'] : $dp['monthly'];
            $dispPeriod = $isYearly ? '/year' : '/month';
            ?>
            <div class="plan-summary">
                <div class="plan-header">
                    <span class="plan-name"><?php echo htmlspecialchars($selectedPlan['name']); ?> Plan</span>
                    <div>
                        <span class="plan-price"><?php echo htmlspecialchars($dispPrice); ?><span><?php echo $dispPeriod; ?></span></span>
                        <?php if ($isYearly): ?>
                        <div style="font-size:12px;color:rgba(255,255,255,0.5);text-align:right;margin-top:2px"><?php echo htmlspecialchars($dp['yearly_breakdown']); ?></div>
                        <?php endif; ?>
                        <?php if ($currency !== 'usd'): ?>
                        <div style="font-size:11px;color:rgba(168,255,168,0.5);text-align:right;margin-top:2px">Charged in <?php echo strtoupper($currency); ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="plan-features">
                    <?php foreach (array_slice($selectedPlan['features'], 0, 4) as $feature): ?>
                    <span class="feature-tag"><?php echo htmlspecialchars($feature); ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            
            <div class="user-info">
                <div class="user-avatar"><?php echo strtoupper(substr($userName, 0, 1)); ?></div>
                <div class="user-details">
                    <div class="user-name"><?php echo htmlspecialchars($userName); ?></div>
                    <div class="user-email"><?php echo htmlspecialchars($userEmail); ?></div>
                </div>
            </div>
            
            <?php if (isset($checkoutError)): ?>
            <div class="error-message">
                <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($checkoutError); ?>
            </div>
            <?php endif; ?>
            
            <?php if ($canceled): ?>
            <div class="canceled-message">
                <i class="fas fa-info-circle"></i> Payment was canceled. You can try again when you're ready.
            </div>
            <?php endif; ?>
            
            <form method="POST" id="checkout-form">
                <input type="hidden" name="checkout" value="1">
                <input type="hidden" name="billing" value="<?php echo htmlspecialchars($billing); ?>">
                <input type="hidden" name="currency" value="<?php echo htmlspecialchars($currency); ?>">
                <button type="submit" class="submit-btn" id="submit-btn">
                    <i class="fas fa-lock"></i>
                    <span id="btn-text">Continue to Payment</span>
                </button>
            </form>
            
            <div class="secure-badge">
                <i class="fas fa-shield-alt"></i>
                You'll be redirected to Stripe's secure checkout
            </div>
            
            <div class="payment-methods">
                <i class="fab fa-cc-visa"></i>
                <i class="fab fa-cc-mastercard"></i>
                <i class="fab fa-cc-amex"></i>
                <i class="fab fa-apple-pay"></i>
                <i class="fab fa-google-pay"></i>
            </div>
            
            <div class="stripe-badge">
                <span>Processed by EqualsNDash</span>
                <span style="margin: 0 8px;">•</span>
                <span>Powered by</span>
                <svg width="50" height="21" viewBox="0 0 60 25" fill="rgba(255,255,255,0.6)">
                    <path d="M59.64 14.28h-8.06c.19 1.93 1.6 2.55 3.2 2.55 1.64 0 2.96-.37 4.05-.95v3.32a8.33 8.33 0 0 1-4.56 1.1c-4.01 0-6.83-2.5-6.83-7.48 0-4.19 2.39-7.52 6.3-7.52 3.92 0 5.96 3.28 5.96 7.5 0 .4-.04 1.26-.06 1.48zm-5.92-5.62c-1.03 0-2.17.73-2.17 2.58h4.25c0-1.85-1.07-2.58-2.08-2.58zM40.95 20.3c-1.44 0-2.32-.6-2.9-1.04l-.02 4.63-4.12.87V5.57h3.76l.08 1.02a4.7 4.7 0 0 1 3.23-1.29c2.9 0 5.62 2.6 5.62 7.4 0 5.23-2.7 7.6-5.65 7.6zM40 9.5c-.95 0-1.54.34-1.97.81l.02 6.12c.4.44.98.78 1.95.78 1.52 0 2.54-1.65 2.54-3.87 0-2.15-1.04-3.84-2.54-3.84zM28.24 5.57h4.13v14.44h-4.13V5.57zm0-4.7L32.37 0v3.36l-4.13.88V.88zm-4.32 9.35v9.79H19.8V5.57h3.7l.12 1.22c1-1.77 3.07-1.41 3.62-1.22v3.79c-.52-.17-2.29-.43-3.32.87zm-8.55 4.72c0 2.43 2.6 1.68 3.12 1.46v3.36c-.55.3-1.54.54-2.89.54a4.15 4.15 0 0 1-4.27-4.24l.01-13.17 4.02-.86v3.54h3.14V9.1h-3.13v5.85zm-4.91.7c0 2.97-2.31 4.66-5.73 4.66a11.2 11.2 0 0 1-4.46-.93v-3.93c1.38.75 3.1 1.31 4.46 1.31.92 0 1.53-.24 1.53-1.01 0-1.84-6.23-1.22-6.23-5.64 0-2.91 2.23-4.62 5.5-4.62 1.37 0 2.75.2 4.09.75v3.88a9.23 9.23 0 0 0-4.1-1.06c-.86 0-1.44.25-1.44.9 0 1.67 6.38 1.03 6.38 5.7z"></path>
                </svg>
            </div>
        </div>
    </div>
    
    <script>
        const form = document.getElementById('checkout-form');
        const btn = document.getElementById('submit-btn');
        const btnText = document.getElementById('btn-text');
        
        form.addEventListener('submit', function() {
            btn.disabled = true;
            btnText.innerHTML = '<span class="spinner" style="display:inline-block;width:16px;height:16px;border:2px solid rgba(255,255,255,0.3);border-top-color:#fff;border-radius:50%;animation:spin 0.8s linear infinite;margin-right:8px;vertical-align:middle;"></span> Redirecting to Stripe...';
        });
    </script>
</body>
</html>
