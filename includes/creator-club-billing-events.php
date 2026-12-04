<?php
declare(strict_types=1);

function az_club_subscription_lookup(PDO $db, ?string $subscription, mixed $metadata): ?array
{
    $token = is_array($metadata) ? ($metadata['azh_club_checkout'] ?? null) : null;
    if ((!is_string($token) || !az_valid_id($token)) && $subscription === null) return null;
    if (!az_club_billing_ready($db)) {
        if (is_string($token) && az_valid_id($token)) throw new AzHttpError(503, 'Club billing upgrade is pending.', 'club_billing_unavailable');
        return null;
    }
    $byToken = is_string($token) && az_valid_id($token);
    $column = $byToken ? 'id' : 'provider_subscription_id';
    $query = $db->prepare("SELECT * FROM creator_club_subscriptions WHERE $column=?");
    $query->execute([$byToken ? $token : $subscription]);
    $row = $query->fetch() ?: null;
    if ($row && $subscription && $row['provider_subscription_id'] && $row['provider_subscription_id'] !== $subscription) {
        throw new AzHttpError(409, 'Stripe subscription does not match this checkout.', 'club_subscription_mismatch');
    }
    return $row;
}

function az_club_subscription_verify_account(array $row, array $object, ?string $customer): void
{
    if (($object['livemode'] ?? null) !== ($row['mode'] === 'live')
        || ($customer && $row['provider_customer_id'] && $customer !== $row['provider_customer_id'])) {
        throw new AzHttpError(409, 'Stripe billing account does not match this checkout.', 'club_subscription_mismatch');
    }
}

function az_club_checkout_event(PDO $db, string $type, array $session): void
{
    $subscription = az_club_stripe_id($session['subscription'] ?? null, 'sub');
    $row = az_club_subscription_lookup($db, $subscription, $session['metadata'] ?? []);
    if (!$row) throw new AzHttpError(409, 'Club checkout is not yet recorded.', 'club_checkout_missing');
    $id = az_club_stripe_id($session['id'] ?? null, 'cs');
    $customer = az_club_stripe_id($session['customer'] ?? null, 'cus');
    az_club_subscription_verify_account($row, $session, $customer);
    if (!$id || ($row['session_id'] && $row['session_id'] !== $id) || ($session['mode'] ?? '') !== 'subscription'
        || ($session['metadata']['azh_club_checkout'] ?? '') !== $row['id'] || ($session['client_reference_id'] ?? '') !== $row['id']) {
        throw new AzHttpError(409, 'Stripe session does not match this Club checkout.', 'club_checkout_mismatch');
    }
    if ($type === 'checkout.session.expired') {
        $db->prepare("UPDATE creator_club_subscriptions SET session_id=?,state='expired',active_checkout_key=NULL,updated_at=?
            WHERE id=? AND state IN ('creating','open') AND provider_subscription_id IS NULL")
            ->execute([$id, az_now(), $row['id']]);
        return;
    }
    if (!$subscription || !$customer || ($session['amount_subtotal'] ?? null) !== (int)$row['monthly_cents']
        || ($session['currency'] ?? '') !== 'usd') {
        throw new AzHttpError(409, 'Stripe did not confirm the Club checkout terms.', 'club_checkout_mismatch');
    }
    $db->prepare("UPDATE creator_club_subscriptions SET session_id=?,provider_subscription_id=?,provider_customer_id=?,
        state=CASE WHEN state IN ('creating','open') THEN 'pending' ELSE state END,updated_at=? WHERE id=? AND state<>'expired'")
        ->execute([$id, $subscription, $customer, az_now(), $row['id']]);
}

function az_club_invoice_identity(array $invoice): array
{
    $details = $invoice['parent']['subscription_details'] ?? $invoice['subscription_details'] ?? [];
    return [az_club_stripe_id($details['subscription'] ?? $invoice['subscription'] ?? null, 'sub'), $details['metadata'] ?? []];
}

/** Fetch current provider evidence before taking the shared commerce write lock. */
function az_club_prepare_invoice(PDO $db, array $eventInvoice, array $cfg): ?array
{
    [$subscription, $metadata] = az_club_invoice_identity($eventInvoice);
    $row = az_club_subscription_lookup($db, $subscription, $metadata);
    if (!$row || in_array($row['state'], ['ended','expired'], true)) return null;
    $invoiceId = az_club_stripe_id($eventInvoice['id'] ?? null, 'in');
    if (!$invoiceId || !$subscription) throw new AzHttpError(409, 'Club invoice identity is incomplete.', 'club_invoice_mismatch');
    $prior = $db->prepare('SELECT 1 FROM creator_club_subscription_invoices WHERE invoice_id=?');
    $prior->execute([$invoiceId]);
    if ($prior->fetchColumn()) return null;
    $invoice = az_provider_stripe_request('GET', '/invoices/' . $invoiceId, ['expand' => ['payments']], $cfg);
    [$confirmedSubscription, $confirmedMetadata] = az_club_invoice_identity($invoice);
    $customer = az_club_stripe_id($invoice['customer'] ?? null, 'cus');
    az_club_subscription_verify_account($row, $invoice, $customer);
    if (($invoice['id'] ?? '') !== $invoiceId || $confirmedSubscription !== $subscription || !$customer
        || ($confirmedMetadata['azh_club_checkout'] ?? '') !== $row['id']) {
        throw new AzHttpError(409, 'Club invoice identity did not match the subscription.', 'club_invoice_mismatch');
    }
    if (($invoice['status'] ?? '') !== 'paid' || ($invoice['collection_method'] ?? '') !== 'charge_automatically'
        || !in_array($invoice['billing_reason'] ?? '', ['subscription_create','subscription_cycle'], true)) return null;
    $total = $invoice['total'] ?? null;
    $paid = $invoice['amount_paid'] ?? null;
    $lines = $invoice['lines']['data'] ?? [];
    $line = $lines[0] ?? [];
    $start = $line['period']['start'] ?? null;
    $end = $line['period']['end'] ?? null;
    if (!is_int($total) || $total < (int)$row['monthly_cents'] || $paid !== $total || ($invoice['amount_remaining'] ?? null) !== 0
        || ($invoice['currency'] ?? '') !== 'usd' || ($invoice['subtotal'] ?? null) !== (int)$row['monthly_cents']
        || count($lines) !== 1 || !empty($invoice['lines']['has_more']) || ($line['quantity'] ?? null) !== 1
        || ($line['amount'] ?? null) !== (int)$row['monthly_cents'] || !is_int($start) || !is_int($end)
        || $start < 1 || $end <= $start || $end - $start > 35 * 86400) {
        throw new AzHttpError(409, 'Club invoice total or service period did not match the purchased tier.', 'club_invoice_mismatch');
    }
    $payments = array_values(array_filter($invoice['payments']['data'] ?? [],
        static fn(array $payment): bool => ($payment['status'] ?? '') === 'paid' && ($payment['amount_paid'] ?? 0) > 0));
    $payment = $payments[0] ?? [];
    $intent = az_club_stripe_id($payment['payment']['payment_intent'] ?? null, 'pi');
    // An invoice marked paid outside Stripe does not include the matching paid PaymentIntent.
    if (!$intent || count($payments) !== 1 || !empty($invoice['payments']['has_more'])
        || ($payment['status'] ?? '') !== 'paid' || ($payment['amount_paid'] ?? null) !== $total) return null;
    $active = az_provider_stripe_request('GET', '/subscriptions/' . $subscription, [], $cfg);
    az_club_subscription_verify_account($row, $active, $customer);
    if (($active['id'] ?? '') !== $subscription || ($active['customer'] ?? '') !== $customer
        || ($active['metadata']['azh_club_checkout'] ?? '') !== $row['id']) {
        throw new AzHttpError(409, 'Club subscription did not match the paid account.', 'club_subscription_mismatch');
    }
    if (in_array($active['status'] ?? '', ['canceled','unpaid','incomplete_expired'], true)) return null;
    if (($active['status'] ?? '') !== 'active') throw new AzHttpError(503, 'Stripe has not activated this subscription yet.', 'club_activation_pending');
    $paidAt = $invoice['status_transitions']['paid_at'] ?? null;
    if (!is_int($paidAt) || $paidAt < 1) throw new AzHttpError(409, 'Club invoice payment date is unavailable.', 'club_invoice_mismatch');
    return ['id' => $invoiceId, 'club' => $row['id'], 'subscription' => $subscription, 'customer' => $customer, 'intent' => $intent,
        'total' => $total, 'start' => gmdate('Y-m-d\TH:i:s\Z', $start), 'end' => gmdate('Y-m-d\TH:i:s\Z', $end),
        'paid_at' => gmdate('Y-m-d\TH:i:s\Z', $paidAt), 'epoch' => $paidAt];
}

function az_club_apply_invoice(PDO $db, array $invoice): void
{
    $existing = $db->prepare('SELECT 1 FROM creator_club_subscription_invoices WHERE invoice_id=?');
    $existing->execute([$invoice['id']]);
    if ($existing->fetchColumn()) return;
    $row = az_club_subscription_lookup($db, $invoice['subscription'], ['azh_club_checkout' => $invoice['club']]);
    if (!$row || in_array($row['state'], ['ended','expired'], true)) return;
    if ($row['provider_customer_id'] && $row['provider_customer_id'] !== $invoice['customer']) {
        throw new AzHttpError(409, 'Club subscriber identity changed.', 'club_subscription_mismatch');
    }
    $entitlement = az_id();
    $otherOrder = $db->prepare('SELECT 1 FROM commerce_orders WHERE provider_payment_id=?');
    $otherOrder->execute([$invoice['intent']]);
    if ($otherOrder->fetchColumn()) throw new AzHttpError(409, 'Payment is already linked to a Shop order.', 'payment_reused');
    az_cart_payment_claim($db, $invoice['intent'], 'club', $entitlement);
    $db->prepare('INSERT INTO creator_club_entitlements(id,fan_id,creator_id,tier_id,origin,begins_at,ends_at,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$entitlement, $row['fan_id'], $row['creator_id'], $row['tier_id'], 'stripe_club_' . $row['mode'],
            $invoice['start'], $invoice['end'], $row['fan_id'], $invoice['paid_at']]);
    $db->prepare('INSERT INTO creator_club_subscription_invoices(invoice_id,subscription_id,entitlement_id,payment_intent,total_cents,paid_at) VALUES(?,?,?,?,?,?)')
        ->execute([$invoice['id'], $row['id'], $entitlement, $invoice['intent'], $invoice['total'], $invoice['paid_at']]);
    $state = in_array($row['state'], ['unpaid','past_due'], true) && (int)$row['provider_event_epoch'] > $invoice['epoch']
        ? $row['state'] : 'subscribed';
    $db->prepare('UPDATE creator_club_subscriptions SET provider_subscription_id=?,provider_customer_id=?,state=?,updated_at=? WHERE id=?')
        ->execute([$invoice['subscription'], $invoice['customer'], $state, az_now(), $row['id']]);
}

function az_club_subscription_event(PDO $db, array $object, string $type, int $epoch): bool
{
    $providerId = az_club_stripe_id($object['id'] ?? null, 'sub');
    $row = az_club_subscription_lookup($db, $providerId, $object['metadata'] ?? []);
    if (!$row) return false;
    $customer = az_club_stripe_id($object['customer'] ?? null, 'cus');
    az_club_subscription_verify_account($row, $object, $customer);
    if (!$providerId || !$customer) throw new AzHttpError(409, 'Stripe subscription identity is incomplete.', 'club_subscription_mismatch');
    if (in_array($row['state'], ['ended','expired'], true)) return true;
    $status = $object['status'] ?? '';
    $ended = $type === 'customer.subscription.deleted' || in_array($status, ['canceled','incomplete_expired'], true);
    if (!$ended && (int)$row['provider_event_epoch'] > $epoch) return true;
    $state = match (true) {
        $ended => 'ended',
        in_array($status, ['unpaid','paused'], true) => 'unpaid',
        $status === 'past_due' && $row['state'] !== 'unpaid' => 'past_due',
        default => $row['state'],
    };
    $db->prepare("UPDATE creator_club_subscriptions SET provider_subscription_id=?,provider_customer_id=?,state=?,
        active_checkout_key=CASE WHEN ?='ended' THEN NULL ELSE active_checkout_key END,
        cancel_at_period_end=?,provider_event_epoch=?,updated_at=? WHERE id=?")
        ->execute([$providerId, $customer, $state, $state, ($object['cancel_at_period_end'] ?? false) === true ? 1 : 0,
            max($epoch, (int)$row['provider_event_epoch']), az_now(), $row['id']]);
    return true;
}

function az_club_invoice_failed(PDO $db, array $invoice, int $epoch): bool
{
    [$subscription, $metadata] = az_club_invoice_identity($invoice);
    $row = az_club_subscription_lookup($db, $subscription, $metadata);
    if (!$row) return false;
    $customer = az_club_stripe_id($invoice['customer'] ?? null, 'cus');
    az_club_subscription_verify_account($row, $invoice, $customer);
    if (!$subscription || !$customer || in_array($row['state'], ['ended','expired'], true)) return true;
    $db->prepare("UPDATE creator_club_subscriptions SET state='past_due',provider_subscription_id=?,provider_customer_id=?,
        provider_event_epoch=?,updated_at=? WHERE id=? AND state NOT IN ('ended','expired','unpaid') AND provider_event_epoch<?")
        ->execute([$subscription, $customer, $epoch, az_now(), $row['id'], $epoch]);
    return true;
}

/** Keep adverse payment evidence even if its invoice event has not arrived yet. */
function az_club_payment_event(PDO $db, string $type, array $object, int $epoch): bool
{
    $intent = az_club_stripe_id($object['payment_intent'] ?? null, 'pi');
    if (!$intent || !az_club_billing_ready($db)) return false;
    $lookup = $db->prepare('SELECT 1 FROM creator_club_subscription_invoices WHERE payment_intent=?');
    $lookup->execute([$intent]);
    $clubPayment = (bool)$lookup->fetchColumn();
    $fullRefund = ($object['refunded'] ?? false) === true || (is_int($object['amount'] ?? null)
        && $object['amount'] > 0 && is_int($object['amount_refunded'] ?? null) && $object['amount_refunded'] >= $object['amount']);
    if ($type === 'charge.refunded' && !$fullRefund) return $clubPayment;
    $query = $db->prepare('SELECT * FROM creator_club_payment_restrictions WHERE payment_intent=?');
    $query->execute([$intent]);
    $old = $query->fetch() ?: null;
    $refunded = (int)($old['refunded'] ?? 0);
    $dispute = $old['dispute_state'] ?? '';
    $last = (int)($old['dispute_epoch'] ?? 0);
    if ($type === 'charge.refunded') $refunded = 1;
    elseif ($epoch > $last || ($epoch === $last && ($type === 'charge.dispute.closed' || $dispute === ''))) {
        $dispute = $type === 'charge.dispute.created' ? 'open' : (($object['status'] ?? '') === 'won' ? 'won' : 'lost');
        $last = $epoch;
    }
    if ($old) {
        $db->prepare('UPDATE creator_club_payment_restrictions SET refunded=?,dispute_state=?,dispute_epoch=? WHERE payment_intent=?')
            ->execute([$refunded, $dispute, $last, $intent]);
    } else {
        $db->prepare('INSERT INTO creator_club_payment_restrictions(refunded,dispute_state,dispute_epoch,payment_intent) VALUES(?,?,?,?)')
            ->execute([$refunded, $dispute, $last, $intent]);
    }
    return $clubPayment;
}
