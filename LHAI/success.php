<?php
/**
 * LHAI Stripe Payment Success Page
 * Activates subscription and redirects back to LittleHavenAI
 */

require_once 'config.php';

// Helper function for Stripe API
function stripeGet($endpoint) {
    $ch = curl_init();
    $url = 'https://api.stripe.com/v1/' . $endpoint;
    
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERPWD, STRIPE_SECRET_KEY . ':');
    
    $response = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);
    
    if ($error) {
        throw new Exception("cURL error: $error");
    }
    
    return json_decode($response, true);
}

$sessionId = $_GET['session_id'] ?? null;
$userId = $_GET['user_id'] ?? null;
$plan = $_GET['plan'] ?? 'premium';
$type = $_GET['type'] ?? 'subscription'; // 'subscription' or 'credits'
$error = null;
$activated = false;
$planName = 'Premium';
$userName = '';
$isCreditPurchase = ($type === 'credits');
$creditsAdded = 0;
$newBalance = 0;

if ($sessionId) {
    try {
        // Get the checkout session
        $session = stripeGet('checkout/sessions/' . $sessionId);
        
        lhai_log("Success: Session ID: $sessionId, payment_status: " . ($session['payment_status'] ?? 'unknown'));
        lhai_log("Success: Session metadata: " . json_encode($session['metadata'] ?? []));
        
        // Verify payment was successful
        if ($session['payment_status'] === 'paid') {
            // Get user info from session metadata
            $userId = $session['metadata']['user_id'] ?? $userId;
            $sessionType = $session['metadata']['type'] ?? 'subscription';
            $customerId = $session['customer'] ?? null;
            
            // ======== CREDIT PURCHASE SUCCESS ========
            if ($sessionType === 'credit_purchase' || $isCreditPurchase) {
                $isCreditPurchase = true;
                $creditsAdded = (int)($session['metadata']['credits'] ?? 0);
                $bonusCredits = (int)($session['metadata']['bonus_credits'] ?? 0);
                $amountUsd = (float)($session['metadata']['amount_usd'] ?? 0);
                
                lhai_log("Success: Credit purchase - userId: $userId, credits: $creditsAdded, bonus: $bonusCredits");
                
                if ($userId && $creditsAdded > 0) {
                    $pdo = getDB();
                    
                    // Verify user exists
                    $checkStmt = $pdo->prepare("SELECT id, username, credit_balance FROM users WHERE id = ?");
                    $checkStmt->execute([$userId]);
                    $existingUser = $checkStmt->fetch();
                    
                    if (!$existingUser) {
                        lhai_log("Success: Credit purchase - User ID $userId not found!", 'ERROR');
                        $error = "User account not found. Please contact support.";
                    } else {
                        $userName = $existingUser['username'] ?? '';
                        $newBalance = (int)($existingUser['credit_balance'] ?? 0);
                        
                        // Check if credits were already added by webhook
                        $checkTx = $pdo->prepare("SELECT id, balance_after FROM credit_transactions WHERE reference_id = ?");
                        $checkTx->execute(['stripe_' . $sessionId]);
                        $existingTx = $checkTx->fetch();
                        
                        if ($existingTx) {
                            // Webhook already processed it
                            $newBalance = (int)$existingTx['balance_after'];
                            $activated = true;
                            lhai_log("Success: Credits already added by webhook. Balance: $newBalance");
                        } else {
                            // Webhook hasn't fired yet - add credits now
                            try {
                                // Ensure columns/tables exist
                                try {
                                    $pdo->exec("ALTER TABLE users ADD COLUMN credit_balance INT DEFAULT 0");
                                } catch (Exception $e) { /* exists */ }
                                
                                $pdo->exec("CREATE TABLE IF NOT EXISTS credit_transactions (
                                    id INT AUTO_INCREMENT PRIMARY KEY,
                                    user_id INT NOT NULL,
                                    amount INT NOT NULL,
                                    balance_after INT NOT NULL,
                                    transaction_type ENUM('purchase', 'bonus', 'usage', 'refund', 'admin_adjust', 'gift') NOT NULL,
                                    description VARCHAR(255),
                                    reference_id VARCHAR(100) DEFAULT NULL,
                                    metadata JSON DEFAULT NULL,
                                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                                    INDEX idx_user_id (user_id),
                                    INDEX idx_reference (reference_id)
                                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                                
                                $pdo->beginTransaction();
                                
                                $row = $pdo->prepare("SELECT credit_balance FROM users WHERE id = ? FOR UPDATE");
                                $row->execute([$userId]);
                                $current = $row->fetch();
                                $currentBalance = (int)($current['credit_balance'] ?? 0);
                                $newBalance = $currentBalance + $creditsAdded;
                                
                                $stmt = $pdo->prepare("UPDATE users SET credit_balance = ? WHERE id = ?");
                                $stmt->execute([$newBalance, $userId]);
                                
                                $description = "Purchased {$creditsAdded} credits (\${$amountUsd})";
                                if ($bonusCredits > 0) $description .= " (includes {$bonusCredits} bonus)";
                                
                                $stmt = $pdo->prepare(
                                    "INSERT INTO credit_transactions (user_id, amount, balance_after, transaction_type, description, reference_id, metadata) 
                                     VALUES (?, ?, ?, 'purchase', ?, ?, ?)"
                                );
                                $stmt->execute([
                                    $userId, $creditsAdded, $newBalance, $description,
                                    'stripe_' . $sessionId,
                                    json_encode(['amount_usd' => $amountUsd, 'bonus_credits' => $bonusCredits, 'stripe_session' => $sessionId, 'payment_method' => 'stripe'])
                                ]);
                                
                                $pdo->commit();
                                $activated = true;
                                lhai_log("Success: Credits added directly. User $userId: $currentBalance → $newBalance (+$creditsAdded)", 'SUCCESS');
                            } catch (Exception $e) {
                                if ($pdo->inTransaction()) $pdo->rollBack();
                                lhai_log("Success: Failed to add credits: " . $e->getMessage(), 'ERROR');
                                $error = "Credits could not be added. The webhook will process your payment shortly. If credits don't appear within 5 minutes, contact support.";
                            }
                        }
                    }
                } else {
                    $error = "Missing payment details. Please contact support with session ID: " . htmlspecialchars($sessionId ?? 'unknown');
                }
            
            // ======== SUBSCRIPTION PURCHASE SUCCESS (original flow) ========
            } else {
            $plan = $session['metadata']['plan'] ?? $plan;
            $subscriptionId = $session['subscription'] ?? null;
            
            lhai_log("Success: Extracted - userId: $userId, plan: $plan, subscriptionId: $subscriptionId, customerId: $customerId");
            
            $plans = PLANS;
            $planName = $plans[$plan]['name'] ?? 'Premium';
            
            if ($userId && $subscriptionId) {
                $pdo = getDB();
                
                // Verify user exists first
                $checkStmt = $pdo->prepare("SELECT id, username, email, is_premium FROM users WHERE id = ?");
                $checkStmt->execute([$userId]);
                $existingUser = $checkStmt->fetch();
                
                if (!$existingUser) {
                    lhai_log("Success: User ID $userId not found in database!", 'ERROR');
                    $error = "User account not found. Please contact support.";
                } else {
                    lhai_log("Success: Found user - ID: {$existingUser['id']}, username: {$existingUser['username']}, current is_premium: {$existingUser['is_premium']}");
                    
                    // Get subscription details from Stripe
                    $subscription = stripeGet('subscriptions/' . $subscriptionId);
                    
                    lhai_log("Success: Stripe subscription response: " . json_encode($subscription));
                    
                    // Validate subscription data
                    if (!$subscription || isset($subscription['error']) || !isset($subscription['current_period_end'])) {
                        lhai_log("Success: Failed to get subscription from Stripe! Response: " . json_encode($subscription), 'ERROR');
                        // Default to 1 month from now if we can't get the actual end date
                        $currentPeriodEnd = date('Y-m-d H:i:s', strtotime('+1 month'));
                        lhai_log("Success: Using fallback expiry date: $currentPeriodEnd", 'WARN');
                    } else {
                        $currentPeriodEnd = date('Y-m-d H:i:s', $subscription['current_period_end']);
                        lhai_log("Success: Subscription period end from Stripe: $currentPeriodEnd");
                    }
                    
                    // Update user's subscription status - upgrade to premium
                    $stmt = $pdo->prepare("
                        UPDATE users SET 
                            is_premium = 1,
                            subscription_tier = ?,
                            subscription_expires = ?,
                            stripe_customer_id = ?,
                            stripe_subscription_id = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([$plan, $currentPeriodEnd, $customerId, $subscriptionId, $userId]);
                    
                    $activated = $stmt->rowCount() > 0;
                    
                    lhai_log("Success: UPDATE executed - rows affected: " . $stmt->rowCount());
                    
                    // Verify the update
                    $verifyStmt = $pdo->prepare("SELECT is_premium, subscription_tier, subscription_expires FROM users WHERE id = ?");
                    $verifyStmt->execute([$userId]);
                    $verifiedUser = $verifyStmt->fetch();
                    lhai_log("Success: After UPDATE - is_premium: {$verifiedUser['is_premium']}, tier: {$verifiedUser['subscription_tier']}, expires: {$verifiedUser['subscription_expires']}");
                    
                    // Log the Stripe payment to crypto_payments table (for admin dashboard)
                    try {
                        // Ensure columns exist
                        try {
                            $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN IF NOT EXISTS payment_method VARCHAR(50) DEFAULT 'bitcoin'");
                            $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN IF NOT EXISTS invoice_number VARCHAR(50) DEFAULT NULL");
                            $pdo->exec("ALTER TABLE crypto_payments MODIFY COLUMN btc_address VARCHAR(100) NULL");
                        } catch (Exception $e) {
                            // Columns might already exist
                        }
                        
                        // Generate invoice number
                        $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(md5($userId . time()), 0, 6));
                        
                        // Get plan price
                        $planPrices = [
                            'premium' => 8.00,
                            'pro' => 20.00
                        ];
                        $amount = $planPrices[$plan] ?? 8.00;
                        
                        // Check if payment already logged (avoid duplicates)
                        $checkStmt = $pdo->prepare("SELECT id FROM crypto_payments WHERE txid = ? LIMIT 1");
                        $checkStmt->execute([$subscriptionId]);
                        
                        if (!$checkStmt->fetch()) {
                            $paymentStmt = $pdo->prepare("
                                INSERT INTO crypto_payments (
                                    user_id, plan_type, amount_usd, payment_method, 
                                    invoice_number, status, confirmed_at, expires_at, txid, btc_address
                                ) VALUES (?, ?, ?, 'stripe', ?, 'confirmed', NOW(), ?, ?, NULL)
                            ");
                            $paymentStmt->execute([
                                $userId, 
                                $plan, 
                                $amount,
                                $invoiceNumber,
                                $currentPeriodEnd,
                                $subscriptionId
                            ]);
                            lhai_log("Success: Payment logged - Invoice: $invoiceNumber, Amount: $amount, Plan: $plan");
                        } else {
                            lhai_log("Success: Payment already logged for subscription $subscriptionId (skipping duplicate)");
                        }
                    } catch (Exception $e) {
                        lhai_log("Success: Failed to log payment: " . $e->getMessage(), 'ERROR');
                    }
                    
                    // Get username for display
                    $userName = $existingUser['username'] ?? '';
                }
            } else {
                lhai_log("Success: Missing userId ($userId) or subscriptionId ($subscriptionId)", 'ERROR');
                $error = "Missing payment information. Please contact support.";
            }
            } // end subscription else block
        } else {
            $error = "Payment not completed. Status: " . ($session['payment_status'] ?? 'unknown');
            lhai_log("Success: Payment not completed - " . $error, 'WARN');
        }
    } catch (Exception $e) {
        lhai_log("Success: Error - " . $e->getMessage(), 'ERROR');
        $error = $e->getMessage();
    }
} else {
    $error = "No session ID provided";
}

$plans = PLANS;
$currentPlan = $plans[$plan] ?? $plans['premium'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $error ? 'Error' : 'Payment Successful'; ?> - LittleHavenAI</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #0a0a0f 0%, #12121a 50%, #0a0a12 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
        }
        .container {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 24px;
            padding: 48px;
            text-align: center;
            max-width: 480px;
            width: 90%;
        }
        .icon {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 24px;
            font-size: 36px;
            animation: scaleIn 0.5s ease-out;
        }
        .icon.success { background: linear-gradient(135deg, #22c55e, #16a34a); }
        .icon.error { background: linear-gradient(135deg, #ef4444, #dc2626); }
        @keyframes scaleIn {
            0% { transform: scale(0); }
            50% { transform: scale(1.2); }
            100% { transform: scale(1); }
        }
        h1 { font-size: 28px; margin-bottom: 12px; }
        .plan-name { color: #a855f7; font-weight: 600; }
        p { color: rgba(255, 255, 255, 0.6); margin-bottom: 32px; line-height: 1.6; }
        .error-detail { 
            background: rgba(239, 68, 68, 0.1); 
            border: 1px solid rgba(239, 68, 68, 0.3);
            padding: 12px; 
            border-radius: 8px; 
            font-size: 12px; 
            color: #fca5a5;
            margin-bottom: 20px;
        }
        .cta-btn {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            background: linear-gradient(135deg, #a855f7, #6366f1);
            color: #fff;
            text-decoration: none;
            padding: 16px 32px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 16px;
            transition: all 0.3s;
        }
        .cta-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 30px rgba(168, 85, 247, 0.3);
        }
        .countdown {
            margin-top: 24px;
            color: rgba(255, 255, 255, 0.4);
            font-size: 14px;
        }
        .features {
            text-align: left;
            background: rgba(255, 255, 255, 0.03);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 24px;
        }
        .features h3 {
            font-size: 14px;
            color: rgba(255, 255, 255, 0.5);
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .feature {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 0;
            font-size: 14px;
            color: rgba(255, 255, 255, 0.8);
        }
        .feature i { color: #22c55e; }
    </style>
</head>
<body>
    <div class="container">
        <?php if ($error || !$activated): ?>
            <div class="icon error">
                <i class="fas fa-times"></i>
            </div>
            <h1>Something Went Wrong</h1>
            <p><?php echo $isCreditPurchase ? "We couldn't complete your credit purchase." : "We couldn't complete your subscription activation."; ?></p>
            <div class="error-detail"><?php echo htmlspecialchars($error ?: 'Database update failed. Your payment was received but activation failed. Please contact support with your session ID: ' . htmlspecialchars($sessionId ?? 'unknown')); ?></div>
            <a href="<?php echo LITTLEHAVEN_URL; ?>/shop.html" class="cta-btn">
                <i class="fas fa-redo"></i>
                Back to Shop
            </a>
        <?php elseif ($isCreditPurchase): ?>
            <div class="icon success">
                <i class="fas fa-check"></i>
            </div>
            <h1>Credits Added!</h1>
            <p>
                <?php if ($userName): ?>
                    Hey <?php echo htmlspecialchars($userName); ?>!
                <?php endif; ?>
                <strong><?php echo number_format($creditsAdded); ?> credits</strong> have been added to your account.
                Your new balance is <strong><?php echo number_format($newBalance); ?> credits</strong>.
            </p>
            
            <div class="features">
                <h3>What You Can Do With Credits</h3>
                <div class="feature"><i class="fas fa-check"></i><span>Chat with Claude AI (5 credits/msg)</span></div>
                <div class="feature"><i class="fas fa-check"></i><span>Generate images (10-15 credits)</span></div>
                <div class="feature"><i class="fas fa-check"></i><span>Use premium AI features</span></div>
                <div class="feature"><i class="fas fa-check"></i><span>Credits never expire</span></div>
            </div>
            
            <a href="<?php echo LITTLEHAVEN_URL; ?>/index.html" class="cta-btn">
                <i class="fas fa-comments"></i>
                Start Chatting
            </a>
            
            <p class="countdown">Redirecting in <span id="countdown">5</span> seconds...</p>
            
            <script>
                let seconds = 5;
                const countdownEl = document.getElementById('countdown');
                const interval = setInterval(() => {
                    seconds--;
                    countdownEl.textContent = seconds;
                    if (seconds <= 0) {
                        clearInterval(interval);
                        window.location.href = '<?php echo LITTLEHAVEN_URL; ?>/shop.html?credits_success=1';
                    }
                }, 1000);
            </script>
        <?php else: ?>
            <div class="icon success">
                <i class="fas fa-check"></i>
            </div>
            <h1>Welcome to <span class="plan-name"><?php echo htmlspecialchars($planName); ?></span>!</h1>
            <p>
                <?php if ($userName): ?>
                    Hey <?php echo htmlspecialchars($userName); ?>! Your subscription is now active.
                <?php else: ?>
                    Your subscription is now active.
                <?php endif; ?>
                You now have access to all <?php echo htmlspecialchars($planName); ?> features.
            </p>
            
            <div class="features">
                <h3>Your <?php echo htmlspecialchars($planName); ?> Benefits</h3>
                <?php foreach ($currentPlan['features'] as $feature): ?>
                <div class="feature">
                    <i class="fas fa-check"></i>
                    <span><?php echo htmlspecialchars($feature); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            
            <a href="<?php echo LITTLEHAVEN_URL; ?>/index.html" class="cta-btn">
                <i class="fas fa-comments"></i>
                Start Chatting
            </a>
            
            <p class="countdown">Redirecting in <span id="countdown">5</span> seconds...</p>
            
            <script>
                let seconds = 5;
                const countdownEl = document.getElementById('countdown');
                const interval = setInterval(() => {
                    seconds--;
                    countdownEl.textContent = seconds;
                    if (seconds <= 0) {
                        clearInterval(interval);
                        window.location.href = '<?php echo LITTLEHAVEN_URL; ?>/index.html';
                    }
                }, 1000);
            </script>
        <?php endif; ?>
    </div>
</body>
</html>
