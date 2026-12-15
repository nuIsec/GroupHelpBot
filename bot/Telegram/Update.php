<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Telegram;

/**
 * Normalized immutable representation of a Telegram Webhook / getUpdates payload.
 */
final class Update
{
    public readonly string $kind;
    public readonly int $updateId;
    public readonly ?array $message;
    public readonly ?array $callbackQuery;
    public readonly ?array $chatMember;
    public readonly ?array $myChatMember;
    public readonly ?array $chatJoinRequest;
    public readonly bool $isEdited;
    public readonly bool $isChannelPost;

    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(public readonly array $raw)
    {
        $this->updateId = (int) ($raw['update_id'] ?? 0);
        $this->callbackQuery = isset($raw['callback_query']) && is_array($raw['callback_query']) ? $raw['callback_query'] : null;
        $this->chatMember = isset($raw['chat_member']) && is_array($raw['chat_member']) ? $raw['chat_member'] : null;
        $this->myChatMember = isset($raw['my_chat_member']) && is_array($raw['my_chat_member']) ? $raw['my_chat_member'] : null;
        $this->chatJoinRequest = isset($raw['chat_join_request']) && is_array($raw['chat_join_request']) ? $raw['chat_join_request'] : null;

        if (isset($raw['message']) && is_array($raw['message'])) {
            $this->kind = 'message';
            $this->message = $raw['message'];
            $this->isEdited = false;
            $this->isChannelPost = false;
        } elseif (isset($raw['edited_message']) && is_array($raw['edited_message'])) {
            $this->kind = 'edited_message';
            $this->message = $raw['edited_message'];
            $this->isEdited = true;
            $this->isChannelPost = false;
        } elseif (isset($raw['channel_post']) && is_array($raw['channel_post'])) {
            $this->kind = 'channel_post';
            $this->message = $raw['channel_post'];
            $this->isEdited = false;
            $this->isChannelPost = true;
        } elseif (isset($raw['edited_channel_post']) && is_array($raw['edited_channel_post'])) {
            $this->kind = 'edited_channel_post';
            $this->message = $raw['edited_channel_post'];
            $this->isEdited = true;
            $this->isChannelPost = true;
        } elseif ($this->callbackQuery !== null) {
            $this->kind = 'callback_query';
            $this->message = isset($this->callbackQuery['message']) && is_array($this->callbackQuery['message']) ? $this->callbackQuery['message'] : null;
            $this->isEdited = false;
            $this->isChannelPost = false;
        } elseif ($this->chatMember !== null) {
            $this->kind = 'chat_member';
            $this->message = null;
            $this->isEdited = false;
            $this->isChannelPost = false;
        } elseif ($this->myChatMember !== null) {
            $this->kind = 'my_chat_member';
            $this->message = null;
            $this->isEdited = false;
            $this->isChannelPost = false;
        } elseif ($this->chatJoinRequest !== null) {
            $this->kind = 'chat_join_request';
            $this->message = null;
            $this->isEdited = false;
            $this->isChannelPost = false;
        } else {
            $this->kind = 'unknown';
            $this->message = null;
            $this->isEdited = false;
            $this->isChannelPost = false;
        }
    }

    public function getChatId(): int
    {
        if ($this->message !== null) {
            return (int) ($this->message['chat']['id'] ?? 0);
        }
        if ($this->chatMember !== null) {
            return (int) ($this->chatMember['chat']['id'] ?? 0);
        }
        if ($this->myChatMember !== null) {
            return (int) ($this->myChatMember['chat']['id'] ?? 0);
        }
        if ($this->chatJoinRequest !== null) {
            return (int) ($this->chatJoinRequest['chat']['id'] ?? 0);
        }
        return 0;
    }

    public function getChatType(): string
    {
        if ($this->message !== null) {
            return (string) ($this->message['chat']['type'] ?? 'private');
        }
        if ($this->chatMember !== null) {
            return (string) ($this->chatMember['chat']['type'] ?? 'supergroup');
        }
        if ($this->myChatMember !== null) {
            return (string) ($this->myChatMember['chat']['type'] ?? 'supergroup');
        }
        if ($this->chatJoinRequest !== null) {
            return (string) ($this->chatJoinRequest['chat']['type'] ?? 'supergroup');
        }
        return 'private';
    }

    public function getChatTitle(): string
    {
        $chat = $this->message['chat']
            ?? $this->chatMember['chat']
            ?? $this->myChatMember['chat']
            ?? $this->chatJoinRequest['chat']
            ?? [];
        if (!empty($chat['title'])) {
            return (string) $chat['title'];
        }
        $first = (string) ($chat['first_name'] ?? '');
        $last = (string) ($chat['last_name'] ?? '');
        return trim($first . ' ' . $last);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFromUser(): ?array
    {
        if ($this->callbackQuery !== null && isset($this->callbackQuery['from']) && is_array($this->callbackQuery['from'])) {
            return $this->callbackQuery['from'];
        }
        if ($this->message !== null && isset($this->message['from']) && is_array($this->message['from'])) {
            return $this->message['from'];
        }
        if ($this->chatMember !== null && isset($this->chatMember['from']) && is_array($this->chatMember['from'])) {
            return $this->chatMember['from'];
        }
        if ($this->chatJoinRequest !== null && isset($this->chatJoinRequest['from']) && is_array($this->chatJoinRequest['from'])) {
            return $this->chatJoinRequest['from'];
        }
        return null;
    }

    public function getUserId(): int
    {
        $user = $this->getFromUser();
        return (int) ($user['id'] ?? 0);
    }

    public function getText(): string
    {
        if ($this->message === null) {
            return '';
        }
        return (string) ($this->message['text'] ?? $this->message['caption'] ?? '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getEntities(): array
    {
        if ($this->message === null) {
            return [];
        }
        $entities = $this->message['entities'] ?? $this->message['caption_entities'] ?? [];
        return is_array($entities) ? $entities : [];
    }

    public function isGroup(): bool
    {
        return in_array($this->getChatType(), ['group', 'supergroup'], true);
    }
}
