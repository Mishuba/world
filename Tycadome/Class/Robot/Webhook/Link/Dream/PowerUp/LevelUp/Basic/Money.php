<?php
require_once __DIR__ . "/core/Core.php";

use Stripe\Customer;
use Stripe\PaymentIntent;
use Stripe\Subscription;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;

class BeginnerServer extends BasicServer
{
    public $stripe;
    public $paymentIntent;
    public $subscription;
    public $customer;
    public $customerId;
    public $amount;
    public $currency;
    public $priceId;

    public function __construct()
    {
        $this->stripe = new StripeClient(getenv("STRIPE_SECRET_KEY"));
    }

    public function getTaxIdType($countryCode): ?string
    {
        $taxIdTypes = [
            "US" => "us_ein",
            "CA" => "ca_bn",
            "GB" => "gb_vat",
        ];
        return $taxIdTypes[$countryCode] ?? null;
    }

    // -------- Stripe Checkout Session --------
public function Donate()
{
    header('Content-Type: application/json');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);

    $amount = (int) (
        $body['payload']['amount']
        ?? $body['amount']
        ?? 0
    ); // expected in cents

    if ($amount < 100 || $amount > 100000) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid amount (must be between $1.00 and $1,000.00)']);
        return;
    }

    try {
        $intent = $this->stripe->paymentIntents->create([
            'amount' => $amount,
            'currency' => 'usd',
            'payment_method_types' => ['card'],
        ]);

        echo json_encode(['clientSecret' => $intent->client_secret]);
    } catch (ApiErrorException $e) {
        error_log('Stripe Donate error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Payment could not be started']);
    }
}

    public function CreateStripeCheckout(array $cartItems, string $successUrl, string $cancelUrl)
    {
        $lineItems = [];

        foreach ($cartItems as $item) {
            $price = floatval($item['price'] ?? 0);
            if ($price <= 0)
                continue;
            $lineItems[] = [
                'price_data' => [
                    'currency' => 'usd',
                    'unit_amount' => (int) ($price * 100), // Stripe in cents
                    'product_data' => ['name' => $item['name'] . ' - ' . $item['variant_name']]
                ],
                'quantity' => $item['quantity']
            ];
        }

        if (empty($lineItems))
            return ['success' => false, 'error' => 'No valid items in cart'];

        try {
            $session = $this->stripe->checkout->sessions->create([
                'payment_method_types' => ['card'],
                'mode' => 'payment',
                'line_items' => $lineItems,
                'success_url' => $successUrl . '?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $cancelUrl
            ]);
            return ['success' => true, 'url' => $session->url, 'id' => $session->id];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function addToCart(array $item, int $quantity)
    {
        if (!isset($_SESSION['ShoppingCartItems']))
            $_SESSION['ShoppingCartItems'] = [];

        $found = false;
        foreach ($_SESSION['ShoppingCartItems'] as &$cartItem) {
            if ($cartItem['variant_id'] === $item['variant_id']) {
                $cartItem['quantity'] += $quantity;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $item['quantity'] = $quantity;
            $_SESSION['ShoppingCartItems'][] = $item;
        }

        return ['item' => $item];
    }

    public function MoneyOne()
{
    header('Content-Type: application/json');

    try {
        $payload = $this->xmljson['payload'] ?? [];
        $action = $this->xmljson['action'] ?? ($payload['action'] ?? '');

        $saveCustomer = !empty($payload['saveCustomer']);
        $this->customerId = $payload['customerId'] ?? ($this->xmljson['id'] ?? null);
        $email = $payload['email'] ?? ($this->customerData['email'] ?? null);
        $customerData = $payload['customerData'] ?? ($this->customerData ?? []);
        $paymentMethodId = $payload['paymentMethodId'] ?? ($this->paymentMethodId ?? null);

        $this->customer = null;

        if ($saveCustomer) {
            if ($this->customerId) {
                $this->customer = $this->stripe->customers->retrieve($this->customerId);
            } elseif (!empty($email)) {
                $this->customer = $this->stripe->customers->create([
                    'email' => $email,
                    'name' => $customerData['name'] ?? '',
                    'description' => $customerData['description'] ?? '',
                    'address' => !empty($customerData['countryCode'])
                        ? ['country' => $customerData['countryCode']]
                        : [],
                ]);
                $this->customerId = $this->customer->id;
            }

            if ($this->customer && $paymentMethodId) {
                $this->stripe->customers->update($this->customer->id, [
                    'invoice_settings' => ['default_payment_method' => $paymentMethodId],
                ]);
            }

            if ($this->customer && !empty($customerData['taxId']) && !empty($customerData['countryCode'])) {
                $taxType = $this->getTaxIdType($customerData['countryCode']);
                if ($taxType) {
                    $this->stripe->customers->createTaxId($this->customer->id, [
                        'type' => $taxType,
                        'value' => $customerData['taxId'],
                    ]);
                }
            }
        }

        $status = 'unknown';
        $clientSecret = null;

        switch ($action) {
            case 'createPaymentIntent':
                $this->amount = (int) ($payload['amount'] ?? ($this->xmljson['amount'] ?? 0));
                $this->currency = $payload['currency'] ?? ($this->xmljson['currency'] ?? 'usd');

                if ($this->amount < 50) {
                    throw new \InvalidArgumentException('Amount must be at least 50 cents.');
                }

                $intentParams = [
                    'amount' => $this->amount,
                    'currency' => $this->currency,
                    'automatic_payment_methods' => ['enabled' => true],
                ];

                if ($this->customerId) {
                    $intentParams['customer'] = $this->customerId;
                }
                if ($email) {
                    $intentParams['receipt_email'] = $email;
                }
                if ($paymentMethodId) {
                    $intentParams['payment_method'] = $paymentMethodId;
                }

                $this->paymentIntent = $this->stripe->paymentIntents->create($intentParams);
                $status = $this->paymentIntent->status;
                $clientSecret = $this->paymentIntent->client_secret ?? null;
                break;

            case 'createSubscription':
                $this->priceId = $payload['priceId'] ?? ($this->xmljson['priceId'] ?? null);
                if (empty($this->priceId)) {
                    throw new \InvalidArgumentException('Stripe priceId is required.');
                }

                if (!$this->customer) {
                    $this->customer = $this->stripe->customers->create([
                        'email' => $email,
                    ]);
                    $this->customerId = $this->customer->id;
                }

                if ($paymentMethodId) {
                    $this->stripe->paymentMethods->attach($paymentMethodId, [
                        'customer' => $this->customer->id,
                    ]);
                    $this->stripe->customers->update($this->customer->id, [
                        'invoice_settings' => ['default_payment_method' => $paymentMethodId],
                    ]);
                }

                $this->subscription = $this->stripe->subscriptions->create([
                    'customer' => $this->customer->id,
                    'items' => [['price' => $this->priceId]],
                    'collection_method' => 'charge_automatically',
                    'payment_behavior' => 'default_incomplete',
                    'expand' => ['latest_invoice.payment_intent'],
                ]);

                $this->paymentIntent = $this->subscription->latest_invoice->payment_intent ?? null;
                $status = $this->paymentIntent->status ?? ($this->subscription->status ?? 'unknown');
                $clientSecret = $this->paymentIntent->client_secret ?? null;
                break;

            case 'Stripe Checkout':
                $cartItems = $_SESSION['ShoppingCartItems'] ?? [];
                if (empty($cartItems)) {
                    $this->respond(['error' => 'Cart is empty'], 400);
                    return;
                }

                $checkout = $this->CreateStripeCheckout(
                    $cartItems,
                    "{$this->allowed_origins[2]}/tfMain.php?type=Printful Checkout",
                    "{$this->allowed_origins[2]}/cancelled.php"
                );

                $this->respond([
                    'success' => !empty($checkout['success']),
                    'checkout_url' => $checkout['url'] ?? null,
                    'session_id' => $checkout['id'] ?? null,
                    'error' => $checkout['error'] ?? null,
                ]);
                return;

            default:
                throw new \InvalidArgumentException('Unsupported action: ' . $action);
        }

        $messages = [
            'succeeded' => 'Payment successful. Thank you!',
            'active' => 'Subscription active.',
            'requires_action' => 'Verification required to complete payment.',
            'requires_payment_method' => 'Payment method issue. Try again.',
            'requires_capture' => 'Bank requires confirmation.',
            'canceled' => 'Payment failed. Try later.',
        ];

        $isOk = in_array($status, ['succeeded', 'active'], true);

        echo json_encode([
            'success' => $isOk,
            'requires_action' => $status === 'requires_action',
            'requires_confirmation' => $status === 'requires_capture',
            'requires_source_action' => $status === 'requires_payment_method',
            'message' => $messages[$status] ?? 'Unknown status',
            'clientSecret' => $clientSecret,
            'payment_intent_client_secret' => $clientSecret,
            'subscriptionId' => $this->subscription->id ?? null,
            'customerId' => $this->customerId,
            'next_step' => $isOk ? (($this->type ?? '') === 'store' ? 'Printful_Order' : 'none') : null,
            'error' => $isOk ? null : ($messages[$status] ?? 'Unknown status'),
        ]);
    } catch (CardException $e) {
        http_response_code(402);
        echo json_encode(['error' => $e->getMessage()]);
    } catch (ApiErrorException $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    } catch (\Exception $e) {
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()]);
    }
}


    public function SendToTfClub($TfCurl, $token, $membership, $FirstName, $LastName, $NickName, $Gender, $Birthday, $Email, $Username, $Password, $ChineseZodiacSign, $WesternZodiacSign, $SpiritAnimal, $CelticTreeZodiacSign, $NativeAmericanZodiacSign, $VerdicAstrologySign, $GuardianAngel, $ChineseElement, $EyeColorMeaning, $GreekMythologyArchetype, $NorseMythologyPatronDeity, $EgyptianZodiacSign, $MayanZodiacSign, $LoveLanguage, $BirthStone, $BirthFlower, $BloodType, $AttachmentStyle, $CharismaType, $BusinessPersonality, $DISC, $SocionicsType, $LearningStyle, $FinancialPersonalityType, $PrimaryMotivationStyle, $CreativeStyle, $ConflictManagementStyle, $TeamRolePreference)
    {
        $LetsDoThis = curl_setopt($TfCurl, CURLOPT_POSTFIELDS, [
            "token" => $token,
            "membership" => $membership,
            "FirstName" => $FirstName,
            "LastName" => $LastName,
            "NickName" => $NickName,
            "Gender" => $Gender,
            "Birthday" => $Birthday,
            "Email" => $Email,
            "Username" => $Username,
            "Password" => $Password,
            "ChineseZodiacSign" => $ChineseZodiacSign,
            "WesternZodiacSign" => $WesternZodiacSign,
            "SpiritAnimal" => $SpiritAnimal,
            "CelticTreeZodiacSign" => $CelticTreeZodiacSign,
            "NativeAmericanZodiacSign" => $NativeAmericanZodiacSign,
            "VedicAstrologySign" => $VerdicAstrologySign,
            "GuardianAngel" => $GuardianAngel,
            "ChineseElement" => $ChineseElement,
            "EyeColorMeaning" => $EyeColorMeaning,
            "GreekMythologyArchetype" => $GreekMythologyArchetype,
            "NorseMythologyPatronDeity" => $NorseMythologyPatronDeity,
            "EgyptianZodiacSign" => $EgyptianZodiacSign,
            "MayanZodiacSign" => $MayanZodiacSign,
            "LoveLanguage" => $LoveLanguage,
            "BirthStone" => $BirthStone,
            "BirthFlower" => $BirthFlower,
            "BloodType" => $BloodType,
            "AttachmentStyle" => $AttachmentStyle,
            "CharismaType" => $CharismaType,
            "BusinessPersonality" => $BusinessPersonality,
            "DISC" => $DISC,
            "SocionicsType" => $SocionicsType,
            "LearningStyle" => $LearningStyle,
            "FinancialPersonalityType" => $FinancialPersonalityType,
            "PrimaryMotivationStyle" => $PrimaryMotivationStyle,
            "CreativeStyle" => $CreativeStyle,
            "ConflictManagementStyle" => $ConflictManagementStyle,
            "TeamRolePreference" => $TeamRolePreference
        ]);
        return $LetsDoThis;
    }

    public function MoneyTwo()
{
    $rawPayload = $this->xml ?: file_get_contents('php://input');
    $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $webhookSecret = getenv('STRIPE_WEBHOOK_SECRET') ?: (defined('WebhookSigningSecret') ? WebhookSigningSecret : '');

    if (empty($webhookSecret)) {
        http_response_code(500);
        header('Content-Type: text/plain');
        echo 'Error: Stripe webhook secret not configured';
        exit();
    }

    try {
        $stripe_webhook_event = Webhook::constructEvent($rawPayload, $sigHeader, $webhookSecret);
    } catch (\UnexpectedValueException $e) {
        http_response_code(400);
        header('Content-Type: text/plain');
        echo 'Webhook Failed: ' . $e->getMessage();
        exit();
    } catch (SignatureVerificationException $e) {
        http_response_code(400);
        header('Content-Type: text/plain');
        error_log('Webhook signature verification failed: ' . $e->getMessage());
        echo 'Webhook Signature Verification Failed: ' . $e->getMessage();
        exit();
    }

    $stripe_webhook_event_type = $stripe_webhook_event->type;

    switch ($stripe_webhook_event_type) {
        case 'charge.captured':
            http_response_code(200);
            header('Content-Type: application/json');
            echo json_encode([
                'status' => 'success',
                'id' => $stripe_webhook_event->data->object->id,
                'event' => $stripe_webhook_event_type,
                'object' => $stripe_webhook_event->object,
                'created' => $stripe_webhook_event->created,
            ]);
            break;

        case 'checkout.session.async_payment_failed':
        case 'checkout.session.async_payment_succeeded':
        case 'checkout.session.expired':
            http_response_code(200);
            header('Content-Type: text/plain');
            echo 'ok';
            break;

        case 'checkout.session.completed':
            http_response_code(200);
            $current_stripe_session = $stripe_webhook_event->data->object;
            $membership = $current_stripe_session->metadata->membership ?? null;

            if (in_array($membership, ['regular', 'vip', 'team'], true)) {
                header('Content-Type: application/json');
                $m = $current_stripe_session->metadata->toArray();

                $SendToTfClub = curl_init('https://www.tsunamiflow.club/server.php');
                curl_setopt($SendToTfClub, CURLOPT_POST, true);
                curl_setopt($SendToTfClub, CURLOPT_RETURNTRANSFER, true);

                $this->SendToTfClub(
                    $SendToTfClub,
                    'TsunamiFlowClubStripeToken',
                    $membership,
                    $m['FirstName'] ?? '',
                    $m['LastName'] ?? '',
                    $m['NickName'] ?? '',
                    $m['Gender'] ?? '',
                    $m['Birthday'] ?? '',
                    $m['Email'] ?? '',
                    $m['Username'] ?? '',
                    $m['Password'] ?? '',
                    $m['ChineseZodiacSign'] ?? '',
                    $m['WesternZodiacSign'] ?? '',
                    $m['SpiritAnimal'] ?? '',
                    $m['CelticTreeZodiacSign'] ?? '',
                    $m['NativeAmericanZodiacSign'] ?? '',
                    $m['VedicAstrologySign'] ?? ($m['VerdicAstrologySign'] ?? ''),
                    $m['GuardianAngel'] ?? '',
                    $m['ChineseElement'] ?? '',
                    $m['EyeColorMeaning'] ?? '',
                    $m['GreekMythologyArchetype'] ?? '',
                    $m['NorseMythologyPatronDeity'] ?? '',
                    $m['EgyptianZodiacSign'] ?? '',
                    $m['MayanZodiacSign'] ?? '',
                    $m['LoveLanguage'] ?? '',
                    $m['BirthStone'] ?? ($m['Birthstone'] ?? ''),
                    $m['BirthFlower'] ?? '',
                    $m['BloodType'] ?? '',
                    $m['AttachmentStyle'] ?? '',
                    $m['CharismaType'] ?? '',
                    $m['BusinessPersonality'] ?? '',
                    $m['DISC'] ?? '',
                    $m['SocionicsType'] ?? '',
                    $m['LearningStyle'] ?? '',
                    $m['FinancialPersonalityType'] ?? '',
                    $m['PrimaryMotivationStyle'] ?? '',
                    $m['CreativeStyle'] ?? '',
                    $m['ConflictManagementStyle'] ?? '',
                    $m['TeamRolePreference'] ?? ''
                );

                curl_exec($SendToTfClub);
                curl_close($SendToTfClub);
            } else {
                header('Content-Type: text/plain');
                echo 'Completed checkout not from website';
            }
            break;

        case 'invoice_payment.paid':
            http_response_code(200);
            header('Content-Type: application/json');
            $obj = $stripe_webhook_event->data->object;
            $this->amount = $obj->amount_paid ?? null;
            $this->currency = $obj->currency ?? null;

            echo json_encode([
                'status' => 'success',
                'id' => $obj->id ?? null,
                'object' => $obj->object ?? null,
                'tfStatus' => $obj->status ?? null,
                'payment_intent_id' => $obj->payment->payment_intent ?? null,
            ]);
            break;

        default:
            http_response_code(200);
            header('Content-Type: text/plain');
            echo 'Unhandled stripe event: ' . $stripe_webhook_event_type;
            break;
    }
}

}
?>