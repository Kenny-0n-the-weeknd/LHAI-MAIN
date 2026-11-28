<?php
/**
 * LHAI Setup Script
 * Run this once to add necessary database columns and download Stripe PHP SDK
 */

require_once 'config.php';

echo "<pre>";
echo "=== LHAI Setup Script ===\n\n";

// 1. Add Stripe and subscription columns to users table
try {
    $pdo = getDB();
    
    echo "1. Adding Stripe and subscription columns to users table...\n";
    
    // Check if columns exist and add them
    $columns = [
        'stripe_customer_id' => "VARCHAR(255) NULL",
        'stripe_subscription_id' => "VARCHAR(255) NULL",
        'subscription_status' => "VARCHAR(50) DEFAULT 'inactive'",
        'subscription_tier' => "VARCHAR(50) DEFAULT 'free'",
        'subscription_type' => "VARCHAR(50) DEFAULT 'free'",
        'subscription_expires' => "DATETIME NULL",
        'is_premium' => "TINYINT(1) DEFAULT 0"
    ];
    
    foreach ($columns as $columnName => $columnDef) {
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE '$columnName'");
        if ($stmt->rowCount() == 0) {
            $pdo->exec("ALTER TABLE users ADD COLUMN $columnName $columnDef");
            echo "   ✓ Added $columnName column\n";
        } else {
            echo "   - $columnName column already exists\n";
        }
    }
    
    // Add index for faster lookups
    try {
        $pdo->exec("CREATE INDEX idx_stripe_customer ON users(stripe_customer_id)");
        echo "   ✓ Added index on stripe_customer_id\n";
    } catch (Exception $e) {
        echo "   - Index already exists or could not be created\n";
    }
    
} catch (Exception $e) {
    echo "   ✗ Error: " . $e->getMessage() . "\n";
}

// 2. Add payment_method column to crypto_payments if not exists
try {
    echo "\n2. Updating crypto_payments table...\n";
    
    $stmt = $pdo->query("SHOW COLUMNS FROM crypto_payments LIKE 'payment_method'");
    if ($stmt->rowCount() == 0) {
        $pdo->exec("ALTER TABLE crypto_payments ADD COLUMN payment_method VARCHAR(50) DEFAULT 'bitcoin' AFTER amount_btc");
        echo "   ✓ Added payment_method column\n";
    } else {
        echo "   - payment_method column already exists\n";
    }
    
} catch (Exception $e) {
    echo "   ✗ Error: " . $e->getMessage() . "\n";
}

// 3. Check for Stripe PHP SDK
echo "\n3. Checking Stripe PHP SDK...\n";
if (file_exists(__DIR__ . '/stripe-php/init.php')) {
    echo "   ✓ Stripe PHP SDK is installed\n";
} else {
    echo "   ✗ Stripe PHP SDK NOT FOUND!\n";
    echo "   \n";
    echo "   To install, run these commands:\n";
    echo "   cd /home/u323475333/domains/equalsndash.com/public_html/LHAI\n";
    echo "   curl -L https://github.com/stripe/stripe-php/archive/refs/tags/v13.0.0.tar.gz -o stripe.tar.gz\n";
    echo "   tar -xzf stripe.tar.gz\n";
    echo "   mv stripe-php-13.0.0 stripe-php\n";
    echo "   rm stripe.tar.gz\n";
}

// 4. Configuration reminder
echo "\n4. Configuration Checklist:\n";
echo "   [ ] Update STRIPE_SECRET_KEY in config.php\n";
echo "   [ ] Update STRIPE_PUBLISHABLE_KEY in config.php\n";
echo "   [ ] Update STRIPE_WEBHOOK_SECRET in config.php\n";
echo "   [ ] Create Stripe products and prices in Stripe Dashboard\n";
echo "   [ ] Update stripe_price_id for each plan in config.php\n";
echo "   [ ] Set up webhook endpoint in Stripe Dashboard:\n";
echo "       URL: https://equalsndash.com/LHAI/webhook.php\n";
echo "       Events: checkout.session.completed, invoice.paid,\n";
echo "               invoice.payment_failed, customer.subscription.updated,\n";
echo "               customer.subscription.deleted\n";

echo "\n=== Setup Complete ===\n";
echo "</pre>";
