<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Driver;

/**
 * Marker for drivers that may transport a withheld-content SMS.
 *
 * A driver implementing this interface promises that it:
 *
 * - reads the body only through Sms::transportMessage(), never Sms::message();
 * - never copies the body into a ProviderSendResult, provider metadata, a
 *   logger call, or an exception message;
 * - keeps no reference to the body after send() returns or throws.
 *
 * SmsService refuses a `store_content => false` request, before any row is
 * written, when the resolved driver does not implement this interface.
 */
interface SupportsWithheldContent
{
}
