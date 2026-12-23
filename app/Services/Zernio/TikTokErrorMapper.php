<?php

namespace App\Services\Zernio;

/**
 * Step 4: Maps Zernio / TikTok error codes and guard blocks into:
 *   - machine-readable `reason_code` (for admin logs & handoffs)
 *   - plain Bangla `seller_message_bn` (STRICTLY zero mention of "Zernio")
 */
class TikTokErrorMapper
{
    /**
     * @return array{reason_code: string, seller_message_bn: string}
     */
    public static function map(string $rawCode, int $httpStatus = 0, string $rawMessage = ''): array
    {
        $code = strtolower(trim($rawCode));
        $msg = strtolower(trim($rawMessage));

        if ($code === 'billing_blocked' || $httpStatus === 402) {
            return [
                'reason_code' => 'billing_blocked',
                'seller_message_bn' => 'TikTok মেসেজ পাঠানো সাময়িকভাবে বন্ধ আছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
            ];
        }

        if ($code === 'wrong_connection_type' || ($httpStatus === 400 && str_contains($msg, 'developer'))) {
            return [
                'reason_code' => 'wrong_connection_type',
                'seller_message_bn' => 'TikTok অ্যাকাউন্টটি পুরোনো পদ্ধতিতে যুক্ত আছে। ডিসকানেক্ট করে নতুনভাবে TikTok Business অ্যাকাউন্ট যুক্ত করুন।',
            ];
        }

        if ($code === 'no_advanced_access' || $code === 'personal_account' || ($httpStatus === 400 && (str_contains($code, 'platform_limitation') || str_contains($msg, 'platform_limitation')))) {
            return [
                'reason_code' => 'no_advanced_access',
                'seller_message_bn' => 'TikTok-এ সরাসরি মেসেজ পাঠাতে Business Account ও Advanced Access চালু থাকতে হবে। TikTok অ্যাপে Business Account চালু করুন।',
            ];
        }

        if ($code === 'no_customer_message' || $code === 'platform_not_supported' || $httpStatus === 400 && str_contains($code, 'not_supported')) {
            return [
                'reason_code' => 'no_customer_message',
                'seller_message_bn' => 'TikTok-এ কাস্টমার আগে মেসেজ না দিলে দোকান থেকে প্রথমে মেসেজ পাঠানো যায় না।',
            ];
        }

        if ($code === 'window_expired') {
            return [
                'reason_code' => 'window_expired',
                'seller_message_bn' => 'কাস্টমারের শেষ মেসেজের ৪৮ ঘণ্টা পেরিয়ে গেছে। কাস্টমার আবার মেসেজ দিলে উত্তর পাঠানো যাবে।',
            ];
        }

        if ($code === 'send_cap_reached') {
            return [
                'reason_code' => 'send_cap_reached',
                'seller_message_bn' => 'এই কথোপকথনে স্বয়ংক্রিয় উত্তরের সীমা পূর্ণ হয়েছে। কাস্টমারের উত্তরের পর বা ইনবক্স থেকে সরাসরি উত্তর দিন।',
            ];
        }

        if ($code === 'message_allowance_exceeded' || ($httpStatus === 403 && str_contains($msg, 'allowance'))) {
            return [
                'reason_code' => 'allowance_exceeded',
                'seller_message_bn' => 'মাসিক মেসেজ সীমা পূর্ণ হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
            ];
        }

        if ($code === 'text_and_image_forbidden') {
            return [
                'reason_code' => 'text_and_image_forbidden',
                'seller_message_bn' => 'TikTok-এ একসাথে লেখা ও ছবি পাঠানো যায় না — শুধু লেখা অথবা শুধু একটি ছবি পাঠান।',
            ];
        }

        return [
            'reason_code' => $code !== '' ? $code : 'tiktok_send_failed',
            'seller_message_bn' => 'TikTok-এ মেসেজ পাঠানো যায়নি। অনুগ্রহ করে ইনবক্স থেকে সরাসরি উত্তর দিন অথবা সংযোগ যাচাই করুন।',
        ];
    }
}
