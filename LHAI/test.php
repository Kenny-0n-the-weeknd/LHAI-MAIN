<?php
echo "<pre style='background:#1a1a2e;color:#eee;padding:20px;font-family:monospace;'>";
echo "<h2 style='color:#4ade80;'>LHAI Diagnostic Tool</h2>";
echo "PHP version: " . phpversion() . "\n\n";

// Test config
try {
    require_once 'config.php';
    echo "<span style='color:#4ade80;'>✓</span> Config loaded OK\n";
    echo "<span style='color:#4ade80;'>✓</span> Database: " . DB_NAME . "\n\n";
    
    // Test DB
    $pdo = getDB();
    echo "<span style='color:#4ade80;'>✓</span> Database connected OK\n\n";
    
    // Check if log file exists
    echo "<h3 style='color:#60a5fa;'>═══ LHAI ERROR LOG ═══</h3>\n";
    if (file_exists(LHAI_LOG_FILE)) {
        $logContent = file_get_contents(LHAI_LOG_FILE);
        $lines = explode("\n", $logContent);
        $lastLines = array_slice($lines, -50); // Last 50 lines
        
        foreach ($lastLines as $line) {
            if (empty(trim($line))) continue;
            
            // Color code by level
            if (strpos($line, '[ERROR]') !== false) {
                echo "<span style='color:#f87171;'>$line</span>\n";
            } elseif (strpos($line, '[WARN]') !== false) {
                echo "<span style='color:#fbbf24;'>$line</span>\n";
            } elseif (strpos($line, '[SUCCESS]') !== false) {
                echo "<span style='color:#4ade80;'>$line</span>\n";
            } else {
                echo "$line\n";
            }
        }
        
        echo "\n<span style='color:#888;'>Log file: " . LHAI_LOG_FILE . "</span>\n";
        echo "<span style='color:#888;'>Size: " . round(filesize(LHAI_LOG_FILE) / 1024, 2) . " KB</span>\n";
    } else {
        echo "<span style='color:#fbbf24;'>No log file yet. Will be created on first logged event.</span>\n";
    }
    
    echo "\n<h3 style='color:#60a5fa;'>═══ USERS TABLE COLUMNS ═══</h3>\n";
    $result = $pdo->query("DESCRIBE users")->fetchAll();
    $importantCols = ['id', 'username', 'email', 'is_premium', 'subscription_tier', 'subscription_expires', 'stripe_customer_id', 'stripe_subscription_id'];
    foreach ($result as $col) {
        $isImportant = in_array($col['Field'], $importantCols);
        $style = $isImportant ? "color:#c084fc;" : "color:#888;";
        echo "<span style='$style'>- {$col['Field']} ({$col['Type']})</span>\n";
    }
    
    echo "\n<h3 style='color:#60a5fa;'>═══ RECENT USERS WITH STRIPE DATA ═══</h3>\n";
    $stmt = $pdo->query("SELECT id, username, email, is_premium, subscription_tier, subscription_expires, stripe_customer_id, stripe_subscription_id FROM users WHERE stripe_customer_id IS NOT NULL OR stripe_subscription_id IS NOT NULL ORDER BY id DESC LIMIT 10");
    $users = $stmt->fetchAll();
    
    if (empty($users)) {
        echo "<span style='color:#fbbf24;'>No users with Stripe data found.</span>\n";
    } else {
        foreach ($users as $user) {
            $premiumStyle = $user['is_premium'] ? "color:#4ade80;" : "color:#f87171;";
            echo "\n<span style='color:#c084fc;'>User ID: {$user['id']}</span>\n";
            echo "  Username: {$user['username']}\n";
            echo "  Email: {$user['email']}\n";
            echo "  <span style='$premiumStyle'>is_premium: " . ($user['is_premium'] ? 'YES' : 'NO') . "</span>\n";
            echo "  subscription_tier: " . ($user['subscription_tier'] ?: 'null') . "\n";
            echo "  subscription_expires: " . ($user['subscription_expires'] ?: 'null') . "\n";
            echo "  stripe_customer_id: " . ($user['stripe_customer_id'] ?: 'null') . "\n";
            echo "  stripe_subscription_id: " . ($user['stripe_subscription_id'] ?: 'null') . "\n";
        }
    }
    
    echo "\n<h3 style='color:#f87171;'>═══ PROBLEM USERS (paid but not premium) ═══</h3>\n";
    $stmt = $pdo->query("SELECT id, username, email, is_premium, subscription_tier, stripe_subscription_id FROM users WHERE stripe_subscription_id IS NOT NULL AND (is_premium = 0 OR is_premium IS NULL)");
    $problemUsers = $stmt->fetchAll();
    
    if (empty($problemUsers)) {
        echo "<span style='color:#4ade80;'>✓ None found - all users with subscriptions are premium!</span>\n";
    } else {
        echo "<span style='color:#f87171;'>⚠ FOUND " . count($problemUsers) . " AFFECTED USERS:</span>\n";
        foreach ($problemUsers as $user) {
            echo "  - ID: {$user['id']}, username: {$user['username']}, is_premium: {$user['is_premium']}, tier: {$user['subscription_tier']}\n";
        }
        
        echo "\n<span style='color:#fbbf24;'>To fix these users, run:</span>\n";
        echo "<code style='background:#2d2d44;padding:5px 10px;border-radius:4px;'>UPDATE users SET is_premium = 1 WHERE stripe_subscription_id IS NOT NULL AND (is_premium = 0 OR is_premium IS NULL);</code>\n";
    }
    
    // Add clear log button
    if (isset($_GET['clear_log']) && $_GET['clear_log'] === 'yes') {
        if (file_exists(LHAI_LOG_FILE)) {
            file_put_contents(LHAI_LOG_FILE, "");
            echo "\n<span style='color:#4ade80;'>✓ Log file cleared!</span>\n";
        }
    }
    
    echo "\n<hr style='border-color:#333;'>";
    echo "<a href='?clear_log=yes' style='color:#f87171;'>Clear Log File</a> | ";
    echo "<a href='?' style='color:#60a5fa;'>Refresh</a>";
    
} catch (Exception $e) {
    echo "<span style='color:#f87171;'>Error: " . $e->getMessage() . "</span>\n";
    echo $e->getTraceAsString();
}
echo "</pre>";
