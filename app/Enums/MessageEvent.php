<?php

namespace App\Enums;

enum MessageEvent: string
{
    case Welcome = 'welcome';
    case PaymentReceived = 'payment_received';
    case VoucherIssued = 'voucher_issued';
    case ExpiryReminder = 'expiry_reminder';
    case Expired = 'expired';
    case InvoiceIssued = 'invoice_issued';
    case Credentials = 'credentials';
    case PaymentInstructions = 'payment_instructions';
    case RouterOffline = 'router_offline';
    case RouterOnline = 'router_online';
    case Manual = 'manual';
}
