<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Inbound;

use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;

/**
 * What an agent reads when a customer sends something Doc 05 FR-13 maps to no message kind: a
 * contact card, a place, a poll. The message is stored as plain text (Doc 04 FR-05 reserves the
 * location and contact kinds; owner ruling 2026-12-29), in the company's default language.
 *
 * A phone number in a contact card is what the customer typed, nothing more: it is text, it is
 * never marked as verified and it never reaches the customer's profile (N-06).
 */
final class ContentLine
{
    /** The longest single value taken from a message: a line must stay a line. */
    private const MAX_PART = 300;

    /**
     * Fields that describe a message instead of being its content (Bot API, "Message").
     * Anything that is in neither list counts as content: better an agent reads "open Telegram"
     * once too often than a customer is not heard.
     */
    private const ENVELOPE = [
        'message_id', 'message_thread_id', 'direct_messages_topic', 'from', 'sender_chat',
        'sender_boost_count', 'sender_business_bot', 'date', 'business_connection_id', 'chat',
        'forward_origin', 'forward_from', 'forward_from_chat', 'forward_from_message_id',
        'forward_signature', 'forward_sender_name', 'forward_date', 'is_topic_message',
        'is_automatic_forward', 'reply_to_message', 'external_reply', 'quote', 'reply_to_story',
        'reply_to_checklist_task_id', 'via_bot', 'edit_date', 'has_protected_content',
        'is_from_offline', 'is_paid_post', 'media_group_id', 'author_signature', 'paid_star_count',
        'entities', 'caption_entities', 'link_preview_options', 'suggested_post_info', 'effect_id',
        'show_caption_above_media', 'has_media_spoiler', 'reply_markup',
    ];

    /** Telegram's "service messages": something happened in the chat, nobody wrote anything. */
    private const SERVICE = [
        'new_chat_members', 'left_chat_member', 'chat_owner_left', 'chat_owner_changed',
        'new_chat_title', 'new_chat_photo', 'delete_chat_photo', 'group_chat_created',
        'supergroup_chat_created', 'channel_chat_created', 'message_auto_delete_timer_changed',
        'migrate_to_chat_id', 'migrate_from_chat_id', 'pinned_message', 'successful_payment',
        'refunded_payment', 'users_shared', 'chat_shared', 'gift', 'unique_gift',
        'gift_upgrade_sent', 'connected_website', 'write_access_allowed', 'passport_data',
        'proximity_alert_triggered', 'boost_added', 'chat_background_set', 'checklist_tasks_done',
        'checklist_tasks_added', 'direct_message_price_changed', 'forum_topic_created',
        'forum_topic_edited', 'forum_topic_closed', 'forum_topic_reopened',
        'general_forum_topic_hidden', 'general_forum_topic_unhidden', 'giveaway_created',
        'giveaway_completed', 'paid_message_price_changed', 'suggested_post_approved',
        'suggested_post_approval_failed', 'suggested_post_declined', 'suggested_post_paid',
        'suggested_post_refunded', 'video_chat_scheduled', 'video_chat_started',
        'video_chat_ended', 'video_chat_participants_invited', 'web_app_data',
    ];

    /** @param array<array-key, mixed> $message */
    public static function isService(array $message): bool
    {
        return array_intersect(self::SERVICE, array_keys($message)) !== [];
    }

    /**
     * The line, or null when the message carries no content at all.
     *
     * @param  array<array-key, mixed>  $message
     */
    public static function for(array $message): ?string
    {
        $known = self::known($message);
        if ($known !== null) {
            return $known;
        }
        if (self::isService($message) || array_diff(array_keys($message), self::ENVELOPE) === []) {
            return null;
        }

        // The customer's own words: whole and as written, like the caption of a photo.
        $caption = is_string($message['caption'] ?? null) ? trim($message['caption']) : '';

        return trim(self::say('other').' '.$caption);
    }

    /** @param array<array-key, mixed> $message */
    private static function known(array $message): ?string
    {
        // A venue arrives with a location beside it, so it is asked first.
        if (is_array($venue = $message['venue'] ?? null)) {
            return self::say('venue', [$venue['title'] ?? null, $venue['address'] ?? null, ...self::point($venue['location'] ?? null)]);
        }
        if (is_array($location = $message['location'] ?? null)) {
            return self::say(isset($location['live_period']) ? 'live_location' : 'location', self::point($location));
        }
        if (is_array($contact = $message['contact'] ?? null)) {
            $name = trim(self::text($contact['first_name'] ?? null).' '.self::text($contact['last_name'] ?? null));

            return self::say('contact', [$name, $contact['phone_number'] ?? null]);
        }
        if (is_array($poll = $message['poll'] ?? null)) {
            return self::write('poll', self::withItems($poll['question'] ?? null, $poll['options'] ?? null));
        }
        if (is_array($checklist = $message['checklist'] ?? null)) {
            return self::write('checklist', self::withItems($checklist['title'] ?? null, $checklist['tasks'] ?? null));
        }
        if (is_array($dice = $message['dice'] ?? null)) {
            return self::say('dice', [trim(self::text($dice['emoji'] ?? null).' '.self::text($dice['value'] ?? null))]);
        }

        return isset($message['story']) ? self::say('story') : null;
    }

    /** "Question (one / two)": every item is cut by itself, never the list (Telegram limits it). */
    private static function withItems(mixed $title, mixed $items): string
    {
        $texts = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $texts[] = self::text(is_array($item) ? ($item['text'] ?? null) : null);
        }
        $list = implode(' / ', array_filter($texts, static fn (string $t): bool => $t !== ''));

        return trim(self::text($title).($list === '' ? '' : ' ('.$list.')'));
    }

    /** @return list<mixed> */
    private static function point(mixed $location): array
    {
        return is_array($location) ? [$location['latitude'] ?? null, $location['longitude'] ?? null] : [];
    }

    /** One line, a sensible length: these values are written by strangers. */
    private static function text(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        $line = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return mb_strlen($line) > self::MAX_PART ? mb_substr($line, 0, self::MAX_PART).'…' : $line;
    }

    /** @param list<mixed> $details */
    private static function say(string $kind, array $details = []): string
    {
        $parts = array_filter(array_map(self::text(...), $details), static fn (string $part): bool => $part !== '');

        return self::write($kind, implode(', ', $parts));
    }

    private static function write(string $kind, string $details): string
    {
        return (string) __('telegram.content.'.$kind, ['details' => $details], self::language());
    }

    private static function language(): string
    {
        // The one adapter instance also runs outside a tenant (the contract suite).
        $language = app(TenantContext::class)->isBound()
            ? app(SettingsRepository::class)->get('tenant.default_language')
            : null;

        return is_string($language) && $language !== '' ? $language : 'en';
    }
}
