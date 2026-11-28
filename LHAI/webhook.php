<?php
/**
 * LHAI Stripe Webhook Handler
 * Handles Stripe events and updates LittleHavenAI subscriptions
 * Uses cURL instead of Stripe PHP SDK
 */

require_once 'config.php';

// Helper function to make Stripe API calls
function stripeGet($endpoint) {
    $ch = curl_init();
    $url = 'https://api.stripe.com/v1/' . $endpoint;
    
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERPWD, STRIPE_SECRET_KEY . ':');
    
    $response = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($response, true);
}

// Verify Stripe webhook signature
function verifyWebhookSignature($payload, $sigHeader, $secret) {
    $elements = explode(',', $sigHeader);
    $timestamp = null;
    $signatures = [];
    
    foreach ($elements as $element) {
        $parts = explode('=', $element, 2);
        if (count($parts) === 2) {
            if ($parts[0] === 't') {
                $timestamp = $parts[1];
            } elseif ($parts[0] === 'v1') {
                $signatures[] = $parts[1];
            }
        }
    }
    
    if (!$timestamp || empty($signatures)) {
        return false;
    }
    
    // Check timestamp (allow 5 minute tolerance)
    if (abs(time() - $timestamp) > 300) {
        return false;
    }
    
    $signedPayload = $timestamp . '.' . $payload;
    $expectedSignature = hash_hmac('sha256', $signedPayload, $secret);
    
    foreach ($signatures as $sig) {
        if (hash_equals($expectedSignature, $sig)) {
            return true;
        }
    }
    
    return false;
}

// Get the webhook payload
$payload = @file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

// Verify signature
if (!verifyWebhookSignature($payload, $sigHeader, STRIPE_WEBHOOK_SECRET)) {
    lhai_log("Webhook: Invalid signature", 'ERROR');
    http_response_code(400);
    exit();
}

$event = json_decode($payload, true);

if (!$event || !isset($event['type'])) {
    http_response_code(400);
    exit();
}

$pdo = getDB();

// Handle the event
switch ($event['type']) {
    case 'checkout.session.completed':
        $session = $event['data']['object'];
        handleCheckoutCompleted($pdo, $session);
        break;
        
    case 'invoice.paid':
        $invoice = $event['data']['object'];
        handleInvoicePaid($pdo, $invoice);
        break;
        
    case 'invoice.payment_failed':
        $invoice = $event['data']['object'];
        handlePaymentFailed($pdo, $invoice);
        break;
        
    case 'customer.subscription.updated':
        $subscription = $event['data']['object'];
        handleSubscriptionUpdated($pdo, $subscription);
        break;
        
    case 'customer.subscription.deleted':
        $subscription = $event['data']['object'];
        handleSubscriptionCancelled($pdo, $subscription);
        break;
        
    default:
        lhai_log('Webhook: Unhandled event: ' . $event['type'], 'WARN');
}

http_response_code(200);
echo json_encode(['received' => true]);

// ============================================================================
// Event Handlers
// ============================================================================

function handleCheckoutCompleted($pdo, $session) {
    $userId = $session['metadata']['user_id'] ?? null;
    $type = $session['metadata']['type'] ?? 'subscription';
    
    lhai_log("Webhook: handleCheckoutCompleted - userId: $userId, type: $type, metadata: " . json_encode($session['metadata'] ?? []));
    
    if (!$userId) {
        lhai_log("Webhook: Checkout completed but no user_id in metadata. Session metadata: " . json_encode($session['metadata'] ?? []), 'ERROR');
        return;
    }
    
    // ======== CREDIT PURCHASE ========
    if ($type === 'credit_purchase') {
        handleCreditPurchaseCompleted($pdo, $session);
        return;
    }
    
    // ======== SUBSCRIPTION PURCHASE (original flow) ========
    $plan = $session['metadata']['plan'] ?? 'premium';
    $subscriptionId = $session['subscription'] ?? null;
    $customerId = $session['customer'] ?? null;
    
    lhai_log("Webhook: Subscription checkout - userId: $userId, plan: $plan, subscriptionId: $subscriptionId, customerId: $customerId");
    
    if (!$subscriptionId) {
        lhai_log("Webhook: No subscription ID in session", 'ERROR');
        return;
    }
    
    // Verify user exists first
    $checkStmt = $pdo->prepare("SELECT id, username, email, is_premium FROM users WHERE id = ?");
    $checkStmt->execute([$userId]);
    $existingUser = $checkStmt->fetch();
    
    if (!$existingUser) {
        lhai_log("Webhook: User ID $userId not found in database!", 'ERROR');
        return;
    }
    
    lhai_log("Webhook: Found user - ID: {$existingUser['id']}, username: {$existingUser['username']}, current is_premium: {$existingUser['is_premium']}");
    
    // Get subscription details via API
    $subscription = stripeGet('subscriptions/' . $subscriptionId);
    
    lhai_log("Webhook: Stripe subscription response: " . json_encode($subscription));
    
    if (!$subscription || isset($subscription['error'])) {
        lhai_log("Webhook: Could not fetch subscription from Stripe: " . json_encode($subscription), 'ERROR');
        // Use fallback expiry date
        $currentPeriodEnd = date('Y-m-d H:i:s', strtotime('+1 month'));
        lhai_log("Webhook: Using fallback expiry date: $currentPeriodEnd", 'WARN');
    } elseif (!isset($subscription['current_period_end'])) {
        lhai_log("Webhook: Subscription missing current_period_end!", 'ERROR');
        $currentPeriodEnd = date('Y-m-d H:i:s', strtotime('+1 month'));
        lhai_log("Webhook: Using fallback expiry date: $currentPeriodEnd", 'WARN');
    } else {
        $currentPeriodEnd = date('Y-m-d H:i:s', $subscription['current_period_end']);
        lhai_log("Webhook: Subscription period end from Stripe: $currentPeriodEnd");
    }
    
    // Update user subscription in database - upgrade to premium
    $stmt = $pdo->prepare("
        UPDATE users SET 
            is_premium = 1,
            subscription_tier = ?,
            subscription_expires = ?,
            stripe_customer_id = ?,
            stripe_subscription_id = ?
        WHERE id = ?
    ");
    $result = $stmt->execute([$plan, $currentPeriodEnd, $customerId, $subscriptionId, $userId]);
    $rowsAffected = $stmt->rowCount();
    
    lhai_log("Webhook: UPDATE executed - result: " . ($result ? 'true' : 'false') . ", rows affected: $rowsAffected");
    
    if ($rowsAffected === 0) {
        lhai_log("Webhook: No rows updated! User ID $userId may not exist or query failed", 'WARN');
    }
    
    // Verify the update worked
    $verifyStmt = $pdo->prepare("SELECT is_premium, subscription_tier, subscription_expires FROM users WHERE id = ?");
    $verifyStmt->execute([$userId]);
    $updatedUser = $verifyStmt->fetch();
    lhai_log("Webhook: After UPDATE - is_premium: {$updatedUser['is_premium']}, tier: {$updatedUser['subscription_tier']}, expires: {$updatedUser['subscription_expires']}");
    
    // Generate invoice number
    $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(md5($userId . time()), 0, 6));
    
    // Ensure payment_method column exists
    try {
        $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN IF NOT EXISTS payment_method VARCHAR(50) DEFAULT 'bitcoin'");
        $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN IF NOT EXISTS invoice_number VARCHAR(50) DEFAULT NULL");
        $pdo->exec("ALTER TABLE crypto_payments MODIFY COLUMN btc_address VARCHAR(100) NULL");
    } catch (Exception $e) {
        // Columns might already exist or table might be different
        lhai_log("Webhook: Column alter warning: " . $e->getMessage(), 'WARN');
    }
    
    // Log the payment in crypto_payments table
    try {
        $stmt = $pdo->prepare("
            INSERT INTO crypto_payments (
                user_id, plan_type, amount_usd, payment_method, 
                invoice_number, status, confirmed_at, expires_at, txid, btc_address
            ) VALUES (?, ?, ?, 'stripe', ?, 'confirmed', NOW(), ?, ?, NULL)
        ");
        
        $plans = PLANS;
        $amount = $plans[$plan]['price_usd'] ?? 8.00;
        
        $stmt->execute([
            $userId, 
            $plan, 
            $amount,
            $invoiceNumber,
            $currentPeriodEnd,
            $subscriptionId
        ]);
        
        lhai_log("Webhook: Payment logged with invoice: $invoiceNumber");
    } catch (Exception $e) {
        lhai_log("Webhook: Failed to log payment: " . $e->getMessage(), 'ERROR');
    }
    
    lhai_log("Subscription activated for user $userId: $plan until $currentPeriodEnd, invoice: $invoiceNumber", 'SUCCESS');
}

function handleInvoicePaid($pdo, $invoice) {
    $customerId = $invoice['customer'] ?? null;
    $subscriptionId = $invoice['subscription'] ?? null;
    
    if (!$subscriptionId) return;
    
    // Get user by stripe customer ID
    $stmt = $pdo->prepare("SELECT id FROM users WHERE stripe_customer_id = ?");
    $stmt->execute([$customerId]);
    $user = $stmt->fetch();
    
    if (!$user) {
        lhai_log("Invoice paid but no user found for customer: $customerId", 'ERROR');
        return;
    }
    
    // Get subscription to find the period end
    $subscription = stripeGet('subscriptions/' . $subscriptionId);
    
    // Validate subscription response
    if (!$subscription || !isset($subscription['current_period_end']) || empty($subscription['current_period_end'])) {
        lhai_log("Invoice paid but failed to get subscription period end for: $subscriptionId - using +1 month fallback", 'WARNING');
        $currentPeriodEnd = date('Y-m-d H:i:s', strtotime('+1 month'));
    } else {
        $currentPeriodEnd = date('Y-m-d H:i:s', $subscription['current_period_end']);
    }
    $plan = $subscription['metadata']['plan'] ?? 'premium';
    
    // Update subscription expiry (renewal)
    $stmt = $pdo->prepare("
        UPDATE users SET 
            is_premium = 1,
            subscription_expires = ?
        WHERE id = ?
    ");
    $stmt->execute([$currentPeriodEnd, $user['id']]);
    
    lhai_log("Invoice paid for user {$user['id']}, plan: $plan, expires: $currentPeriodEnd", 'SUCCESS');
    
    // Log renewal payment
    $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(md5($user['id'] . time()), 0, 6));
    $amount = ($invoice['amount_paid'] ?? 0) / 100; // Stripe amounts are in cents
    
    $stmt = $pdo->prepare("
        INSERT INTO crypto_payments (
            user_id, plan_type, amount_usd, payment_method,
            invoice_number, status, confirmed_at, expires_at, txid
        ) VALUES (?, ?, ?, 'stripe', ?, 'confirmed', NOW(), ?, ?)
    ");
    $stmt->execute([
        $user['id'],
        $plan,
        $amount,
        $invoiceNumber,
        $currentPeriodEnd,
        $invoice['id'] ?? $subscriptionId
    ]);
    
    lhai_log("Invoice paid - renewal for user {$user['id']} until $currentPeriodEnd", 'SUCCESS');
}

function handlePaymentFailed($pdo, $invoice) {
    $customerId = $invoice['customer'] ?? null;
    
    // Get user
    $stmt = $pdo->prepare("SELECT id, email FROM users WHERE stripe_customer_id = ?");
    $stmt->execute([$customerId]);
    $user = $stmt->fetch();
    
    if (!$user) return;
    
    // Log the failure
    lhai_log("Payment failed for user {$user['id']}", 'ERROR');
    
    // TODO: Send email notification about failed payment
}

function handleSubscriptionUpdated($pdo, $subscription) {
    $customerId = $subscription['customer'] ?? null;
    $status = $subscription['status'] ?? 'unknown';
    $subscriptionId = $subscription['id'] ?? null;
    
    lhai_log("Subscription updated for customer $customerId: status $status, sub_id: $subscriptionId");
}

function handleSubscriptionCancelled($pdo, $subscription) {
    $customerId = $subscription['customer'] ?? null;
    $currentPeriodEnd = isset($subscription['current_period_end']) 
        ? date('Y-m-d H:i:s', $subscription['current_period_end']) 
        : null;
    
    // Keep premium until end of billing period, then remove
    // For now, just clear subscription ID - premium expires naturally
    $stmt = $pdo->prepare("
        UPDATE users SET 
            stripe_subscription_id = NULL
        WHERE stripe_customer_id = ?
    ");
    $stmt->execute([$customerId]);
    
    lhai_log("Subscription cancelled for customer $customerId, access until " . ($currentPeriodEnd ?? 'unknown'));
}

/**
 * Handle credit purchase completed
 * Called when checkout.session.completed has type=credit_purchase in metadata
 */
function handleCreditPurchaseCompleted($pdo, $session) {
    $userId = (int)($session['metadata']['user_id'] ?? 0);
    $totalCredits = (int)($session['metadata']['credits'] ?? 0);
    $bonusCredits = (int)($session['metadata']['bonus_credits'] ?? 0);
    $packageId = $session['metadata']['package_id'] ?? 'custom';
    $amountUsd = (float)($session['metadata']['amount_usd'] ?? 0);
    $sessionId = $session['id'] ?? '';
    $customerId = $session['customer'] ?? null;
    
    lhai_log("Webhook: Credit purchase - userId: $userId, credits: $totalCredits, bonus: $bonusCredits, amount: \$$amountUsd, session: $sessionId");
    
    if (!$userId || !$totalCredits) {
        lhai_log("Webhook: Credit purchase missing userId ($userId) or credits ($totalCredits)", 'ERROR');
        return;
    }
    
    // Verify user exists
    $checkStmt = $pdo->prepare("SELECT id, username, email, credit_balance FROM users WHERE id = ?");
    $checkStmt->execute([$userId]);
    $user = $checkStmt->fetch();
    
    if (!$user) {
        lhai_log("Webhook: Credit purchase - User ID $userId not found!", 'ERROR');
        return;
    }
    
    lhai_log("Webhook: Credit purchase - Found user: {$user['username']}, current balance: {$user['credit_balance']}");
    
    // Check if already processed (prevent double-crediting)
    $checkTx = $pdo->prepare("SELECT id FROM credit_transactions WHERE reference_id = ?");
    $checkTx->execute(['stripe_' . $sessionId]);
    if ($checkTx->fetch()) {
        lhai_log("Webhook: Credit purchase already processed for session $sessionId (skipping duplicate)", 'WARN');
        return;
    }
    
    // Ensure credit_balance column exists
    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN credit_balance INT DEFAULT 0");
    } catch (Exception $e) { /* Column exists */ }
    
    // Ensure credit_transactions table exists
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
    
    // Add credits with row-level locking
    $pdo->beginTransaction();
    try {
        $row = $pdo->prepare("SELECT credit_balance FROM users WHERE id = ? FOR UPDATE");
        $row->execute([$userId]);
        $current = $row->fetch();
        
        $currentBalance = (int)($current['credit_balance'] ?? 0);
        $newBalance = $currentBalance + $totalCredits;
        
        // Update balance
        $stmt = $pdo->prepare("UPDATE users SET credit_balance = ? WHERE id = ?");
        $stmt->execute([$newBalance, $userId]);
        
        // Build description
        $description = "Purchased {$totalCredits} credits (\${$amountUsd})";
        if ($bonusCredits > 0) {
            $description .= " (includes {$bonusCredits} bonus)";
        }
        
        // Log transaction
        $stmt = $pdo->prepare(
            "INSERT INTO credit_transactions (user_id, amount, balance_after, transaction_type, description, reference_id, metadata) 
             VALUES (?, ?, ?, 'purchase', ?, ?, ?)"
        );
        $stmt->execute([
            $userId, 
            $totalCredits, 
            $newBalance, 
            $description,
            'stripe_' . $sessionId,
            json_encode([
                'package_id' => $packageId,
                'amount_usd' => $amountUsd,
                'bonus_credits' => $bonusCredits,
                'stripe_session' => $sessionId,
                'stripe_customer' => $customerId,
                'payment_method' => 'stripe'
            ])
        ]);
        
        $pdo->commit();
        
        lhai_log("Webhook: Credits added! User $userId: {$currentBalance} → {$newBalance} (+{$totalCredits})", 'SUCCESS');
        
        // Also log to crypto_payments for admin dashboard consistency
        try {
            $invoiceNumber = 'CRD-' . date('Ymd') . '-' . strtoupper(substr(md5($userId . $sessionId), 0, 6));
            
            try {
                $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN IF NOT EXISTS payment_method VARCHAR(50) DEFAULT 'bitcoin'");
                $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN IF NOT EXISTS invoice_number VARCHAR(50) DEFAULT NULL");
                $pdo->exec("ALTER TABLE crypto_payments MODIFY COLUMN btc_address VARCHAR(100) NULL");
            } catch (Exception $e) { /* Columns exist */ }
            
            $stmt = $pdo->prepare("
                INSERT INTO crypto_payments (
                    user_id, plan_type, amount_usd, payment_method, 
                    invoice_number, status, confirmed_at, txid, btc_address
                ) VALUES (?, 'credits', ?, 'stripe', ?, 'confirmed', NOW(), ?, NULL)
            ");
            $stmt->execute([
                $userId,
                $amountUsd,
                $invoiceNumber,
                $sessionId
            ]);
            lhai_log("Webhook: Credit payment logged with invoice: $invoiceNumber");
        } catch (Exception $e) {
            lhai_log("Webhook: Failed to log credit payment: " . $e->getMessage(), 'WARN');
        }
        
    } catch (Exception $e) {
        $pdo->rollBack();
        lhai_log("Webhook: Failed to add credits: " . $e->getMessage(), 'ERROR');
    }
}
