<?php
/**
 * LHAI Stripe Payment Cancelled Page
 */

require_once 'config.php';

$plan = $_GET['plan'] ?? 'premium';
$plans = PLANS;
$planName = $plans[$plan]['name'] ?? 'Premium';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Cancelled - LittleHavenAI</title>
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
        .cancel-container {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 24px;
            padding: 48px;
            text-align: center;
            max-width: 480px;
            width: 90%;
        }
        .cancel-icon {
            width: 80px;
            height: 80px;
            background: rgba(239, 68, 68, 0.2);
            border: 2px solid rgba(239, 68, 68, 0.5);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 24px;
            font-size: 36px;
            color: #ef4444;
        }
        h1 {
            font-size: 24px;
            margin-bottom: 12px;
        }
        p {
            color: rgba(255, 255, 255, 0.6);
            margin-bottom: 32px;
            line-height: 1.6;
        }
        .btn-group {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 16px 32px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 15px;
            text-decoration: none;
            transition: all 0.3s;
        }
        .btn-primary {
            background: linear-gradient(135deg, #a855f7, #6366f1);
            color: #fff;
        }
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 30px rgba(168, 85, 247, 0.3);
        }
        .btn-secondary {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.1);
            color: rgba(255, 255, 255, 0.8);
        }
        .btn-secondary:hover {
            background: rgba(255, 255, 255, 0.1);
        }
        .help-text {
            margin-top: 24px;
            font-size: 13px;
            color: rgba(255, 255, 255, 0.4);
        }
        .help-text a {
            color: #a855f7;
            text-decoration: none;
        }
    </style>
</head>
<body>
    <div class="cancel-container">
        <div class="cancel-icon">
            <i class="fas fa-times"></i>
        </div>
        <h1>Payment Cancelled</h1>
        <p>No worries! Your payment was cancelled and you haven't been charged. You can try again whenever you're ready.</p>
        
        <div class="btn-group">
            <a href="<?= LITTLEHAVEN_URL ?>/payment-select.html?plan=<?= htmlspecialchars($plan) ?>" class="btn btn-primary">
                <i class="fas fa-redo"></i>
                Try Again
            </a>
            <a href="<?= LITTLEHAVEN_URL ?>/index.html" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i>
                Back to App
            </a>
        </div>
        
        <p class="help-text">
            Having issues? <a href="mailto:support@littlehavenai.com">Contact Support</a>
        </p>
    </div>
</body>
</html>
