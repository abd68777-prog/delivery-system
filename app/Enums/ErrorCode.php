<?php

namespace App\Enums;

/**
 * Stable error codes the frontend relies on (openapi.yaml: ErrorCode).
 *
 * Every case has an Arabic message in lang/ar/errors.php keyed by its value.
 */
enum ErrorCode: string
{
    // Generic
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case ServerError = 'SERVER_ERROR';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';

    // Accounts
    case AccountNotAuthorized = 'ACCOUNT_NOT_AUTHORIZED';
    case AccountInactive = 'ACCOUNT_INACTIVE';
    case LastActiveAdmin = 'LAST_ACTIVE_ADMIN';
    case SelfDeactivation = 'SELF_DEACTIVATION';

    // Customers
    case CustomerNotFound = 'CUSTOMER_NOT_FOUND';
    case MobileTaken = 'MOBILE_TAKEN';

    // Captains
    case CaptainLimitReached = 'CAPTAIN_LIMIT_REACHED';
    case CaptainBusyConfirmRequired = 'CAPTAIN_BUSY_CONFIRM_REQUIRED';
    case CaptainAbsent = 'CAPTAIN_ABSENT';
    case CaptainInactive = 'CAPTAIN_INACTIVE';
    case CaptainHasOpenOrder = 'CAPTAIN_HAS_OPEN_ORDER';
    case CaptainAlreadyAbsent = 'CAPTAIN_ALREADY_ABSENT';
    case CaptainNotAbsent = 'CAPTAIN_NOT_ABSENT';
    case CaptainMobileTaken = 'CAPTAIN_MOBILE_TAKEN';

    // Orders
    case InvalidTransition = 'INVALID_TRANSITION';
    case OrderFinal = 'ORDER_FINAL';
    case OrderLocked = 'ORDER_LOCKED';
    case StaleOrder = 'STALE_ORDER';
    case OrderHasNoCaptain = 'ORDER_HAS_NO_CAPTAIN';
    case ShareGreaterThanFee = 'SHARE_GREATER_THAN_FEE';
    case CancelReasonInactive = 'CANCEL_REASON_INACTIVE';

    // Accounting
    case PaymentExceedsBalance = 'PAYMENT_EXCEEDS_BALANCE';
    case NoPaymentToCancel = 'NO_PAYMENT_TO_CANCEL';
    case PaymentNotLast = 'PAYMENT_NOT_LAST';

    public function status(): int
    {
        return match ($this) {
            self::ValidationFailed => 422,
            self::Unauthenticated => 401,
            self::Forbidden, self::AccountNotAuthorized, self::AccountInactive => 403,
            self::NotFound, self::CustomerNotFound => 404,
            self::MethodNotAllowed => 405,
            self::TooManyRequests => 429,
            self::ServerError => 500,
            self::ServiceUnavailable => 503,
            default => 409,
        };
    }

    /**
     * The Arabic message (the reason and what to do).
     *
     * @param  array<string, mixed>  $replace
     */
    public function message(array $replace = []): string
    {
        return __("errors.{$this->value}", $replace);
    }
}
