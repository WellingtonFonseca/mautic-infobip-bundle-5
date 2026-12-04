<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;
/**
 * What a delivery error of Infobip means for us. Names are the ones of Infobip's "Error code reference"
 * (docs/infobip-referencias.md); the text of each is the translation `mautic.infobip.report.error.<NAME>`.
 *
 * An unknown error is read from Infobip's own "permanent" flag: temporary, or permanent_other (no resend, but the
 * contact is NOT marked Do Not Contact, as the code is not known to be about the contact).
 */
class InfobipErrorCodes
{
    /** The number does not exist, is deactivated or cannot get SMS: Do Not Contact, bounced (like an email bounce). */
    public const KIND_CONTACT_BOUNCE = 'contact_bounce';

    /** The contact (or a blocklist) refuses SMS (STOP): Do Not Contact, unsubscribed. */
    public const KIND_CONTACT_UNSUBSCRIBE = 'contact_unsubscribe';

    /** The problem is the account (limit, credit, sender, spam): an alert for the admin. */
    public const KIND_ACCOUNT = 'account';

    /** May work on another try: the only kind the resend is open for. */
    public const KIND_TEMPORARY = 'temporary';

    /** Permanent for Infobip, not a code we know: no resend, no Do Not Contact. */
    public const KIND_PERMANENT_OTHER = 'permanent_other';

    private const MAP = [
        'EC_UNKNOWN_SUBSCRIBER' => self::KIND_CONTACT_BOUNCE,
        'EC_ILLEGAL_SUBSCRIBER' => self::KIND_CONTACT_BOUNCE,
        'EC_TELESERVICE_NOT_PROVISIONED' => self::KIND_CONTACT_BOUNCE,
        'EC_DEST_ADDRESS_UNABLE_TO_RECEIVE_SMS' => self::KIND_CONTACT_BOUNCE,
        'EC_INVALID_CLIENT_NETWORK' => self::KIND_CONTACT_BOUNCE,
        'EC_DESTINATION_NOT_SMS_PROVISIONED' => self::KIND_CONTACT_BOUNCE,
        'EC_DEST_ADDRESS_SUSPENDED' => self::KIND_CONTACT_BOUNCE,
        'EC_DEACTIVATED_LIST' => self::KIND_CONTACT_BOUNCE,
        'EC_CONTENT_BLOCKED' => self::KIND_CONTACT_UNSUBSCRIBE,
        'EC_BLOCKED_BY_CAMPAIGN_BLACKLIST' => self::KIND_CONTACT_UNSUBSCRIBE,
        'EC_BLACKLISTED_DESTINATIONADDRESS' => self::KIND_CONTACT_UNSUBSCRIBE,
        'EC_DEST_ADDRESS_BLACKLISTED' => self::KIND_CONTACT_UNSUBSCRIBE,
        'EC_SC_BLOCKED_BY_END_USER' => self::KIND_CONTACT_UNSUBSCRIBE,
        'EC_MONTHLY_LIMIT_REACHED' => self::KIND_ACCOUNT,
        'EC_BLACKLISTED_SENDERADDRESS' => self::KIND_ACCOUNT,
        'EC_REJECTED_SPAM_BY_OPERATOR' => self::KIND_ACCOUNT,
        'EC_SIGNALS_HARD_LIMIT_REACHED' => self::KIND_ACCOUNT,
        'EC_SIGNALS_BLOCKED' => self::KIND_ACCOUNT,
        'EC_ACCOUNT_ACCESS_DENIED' => self::KIND_ACCOUNT,
        'EC_INVALID_SOURCE_ADDRESS' => self::KIND_ACCOUNT,
        'EC_LIMIT_REACHED' => self::KIND_ACCOUNT,
        'EC_QUOTA_REACHED' => self::KIND_ACCOUNT,
        'REJECTED_NOT_ENOUGH_CREDITS' => self::KIND_ACCOUNT,
        'REJECTED_SENDER' => self::KIND_ACCOUNT,
        'REJECTED_PREFIX_MISSING' => self::KIND_ACCOUNT,
        'EC_ABSENT_SUBSCRIBER_SM' => self::KIND_TEMPORARY,
        'EC_ABSENT_SUBSCRIBER' => self::KIND_TEMPORARY,
        'EC_UNKNOWN_BASE_STATION' => self::KIND_TEMPORARY,
        'EC_ROAMING_NOT_ALLOWED' => self::KIND_TEMPORARY,
        'EC_CALL_BARRED' => self::KIND_TEMPORARY,
        'EC_USER_OUT_OF_CREDIT' => self::KIND_TEMPORARY,
        'EC_SUBSCRIBER_BUSY_FOR_MT_SMS' => self::KIND_TEMPORARY,
        'EC_SM_DELIVERY_FAILURE' => self::KIND_TEMPORARY,
        'EC_MESSAGE_WAITING_LIST_FULL' => self::KIND_TEMPORARY,
        'EC_SYSTEM_FAILURE' => self::KIND_TEMPORARY,
        'EC_SM_DF_MEMORYCAPACITYEXCEEDED' => self::KIND_TEMPORARY,
        'EC_NO_RESPONSE' => self::KIND_TEMPORARY,
        'EC_NO_RADIO_RESOURCE_AVAILABLE' => self::KIND_TEMPORARY,
        'EC_TIME_OUT' => self::KIND_TEMPORARY,
        'EC_UNKNOWN_ERROR' => self::KIND_TEMPORARY,
    ];

    public static function kindOf(string $name, ?bool $permanent = null): string
    {
        if (isset(self::MAP[$name])) {
            return self::MAP[$name];
        }

        return true === $permanent ? self::KIND_PERMANENT_OTHER : self::KIND_TEMPORARY;
    }

    /**
     * The translation key of the text of a known error, null for a name we do not know (the caller shows Infobip's description).
     */
    public static function textKey(string $name): ?string
    {
        return isset(self::MAP[$name]) ? 'mautic.infobip.report.error.'.$name : null;
    }

    public static function isContactKind(?string $kind): bool
    {
        return self::KIND_CONTACT_BOUNCE === $kind || self::KIND_CONTACT_UNSUBSCRIBE === $kind;
    }
}
