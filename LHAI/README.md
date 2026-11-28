# LHAI - LittleHavenAI Stripe Payment Processor

This folder handles Stripe payment processing for LittleHavenAI subscriptions.

## Setup Instructions

### 1. Run the Setup Script
Visit: `https://equalsndash.com/LHAI/setup.php`

This will:
- Add necessary database columns
- Show you what else needs to be configured

### 2. Install Stripe PHP SDK
SSH into the server and run:
```bash
cd /home/u323475333/domains/equalsndash.com/public_html/LHAI
curl -L https://github.com/stripe/stripe-php/archive/refs/tags/v13.0.0.tar.gz -o stripe.tar.gz
tar -xzf stripe.tar.gz
mv stripe-php-13.0.0 stripe-php
rm stripe.tar.gz
```

### 3. Configure Stripe API Keys
Edit `config.php` and update:
- `STRIPE_SECRET_KEY` - Your Stripe secret key (sk_live_xxx or sk_test_xxx)
- `STRIPE_PUBLISHABLE_KEY` - Your Stripe publishable key (pk_live_xxx or pk_test_xxx)
- `STRIPE_WEBHOOK_SECRET` - Your webhook signing secret (whsec_xxx)

### 4. Create Products in Stripe Dashboard
1. Go to Stripe Dashboard > Products
2. Create "Premium" product with $8/month recurring price
3. Create "Pro" product with $20/month recurring price
4. Copy the Price IDs and update them in `config.php`

### 5. Set Up Webhook
1. Go to Stripe Dashboard > Developers > Webhooks
2. Add endpoint: `https://equalsndash.com/LHAI/webhook.php`
3. Select events:
   - `checkout.session.completed`
   - `invoice.paid`
   - `invoice.payment_failed`
   - `customer.subscription.updated`
   - `customer.subscription.deleted`
4. Copy the webhook signing secret to `config.php`

## How It Works

1. User clicks "Credit or Debit Card" on LittleHavenAI
2. They're redirected to `checkout.php` with their plan and session token
3. `checkout.php` creates a Stripe Checkout session and redirects to Stripe
4. User completes payment on Stripe's hosted page
5. Stripe sends webhook to `webhook.php`
6. `webhook.php` updates the user's subscription in the shared database
7. User is redirected to `success.php` which shows confirmation and redirects back to LittleHavenAI

## Files

- `config.php` - Configuration and database connection
- `checkout.php` - Creates Stripe Checkout session
- `webhook.php` - Handles Stripe webhooks
- `success.php` - Payment success page
- `cancel.php` - Payment cancelled page
- `setup.php` - One-time setup script

## Testing

Use Stripe test mode and test card numbers:
- `4242 4242 4242 4242` - Successful payment
- `4000 0000 0000 0002` - Card declined
- Any future expiry date and any 3-digit CVC

## Security Notes

- The webhook validates Stripe's signature to prevent fake events
- User sessions are validated against the LittleHavenAI database
- All sensitive keys should be moved to environment variables in production
