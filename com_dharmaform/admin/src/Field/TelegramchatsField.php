<?php

/**
 * Dharma Form — универсальные формы для Joomla 5.2+ и 6+.
 *
 * @package    com_dharmaform
 * @copyright  (C) 2026 Dharma. Все права защищены.
 * @license    GNU General Public License версии 2 или новее; см. LICENSE.txt
 */

declare(strict_types=1);

namespace Dharma\Component\DharmaForm\Administrator\Field;

use Joomla\CMS\Component\ComponentHelper;
use Dharma\Component\DharmaForm\Administrator\Service\Http;
use Joomla\CMS\Language\Text;

\defined('_JEXEC') or die;

/**
 * Чаты и каналы Telegram для уведомлений. По сохранённому токену бота
 * спрашивает у Bot API, где бот уже получал сообщения или куда его добавили, и предлагает эти чаты списком. Чат или
 * `@канал`, которых в списке нет, можно ввести вручную. Токен и ответ Telegram в форму и журнал не попадают.
 */
class TelegramchatsField extends NotificationChatsField
{
    protected $type = 'Telegramchats';

    protected const CHANNEL = 'telegram';

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /** Почему список пуст: короткое пояснение под полем (без токена и ответа Telegram). */
    private static string $note = '';

    public static function discoverSaved(): array
    {
        $token = trim((string) ComponentHelper::getParams('com_dharmaform')->get('notify_telegram_token', ''));
        if (!preg_match('~^\d+:[A-Za-z0-9_-]{20,}$~', $token)) {
            return ['chats' => [], 'message' => Text::_('COM_DHARMAFORM_TEST_NO_TOKEN')];
        }
        $chats = self::discover($token);

        return ['chats' => $chats, 'message' => self::$note];
    }

    /** @return array<string, string> номер чата => название */
    private static function discover(string $token): array
    {
        $key = hash('sha256', $token);

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $chats = [];

        try {
            $response = Http::get('https://api.telegram.org/bot' . $token . '/getUpdates?limit=100', ['Accept' => 'application/json'], 6);
            $payload  = json_decode((string) $response->body, true);

            if ((int) $response->code !== 200 || !\is_array($payload) || empty($payload['ok'])) {
                self::$note = Text::sprintf('COM_DHARMAFORM_CHATS_NOTE_API', (int) $response->code);
            } elseif (empty($payload['result'])) {
                self::$note = Text::_('COM_DHARMAFORM_CHATS_NOTE_EMPTY');
            }

            if ((int) $response->code === 200 && \is_array($payload) && !empty($payload['ok'])) {
                foreach ($payload['result'] ?? [] as $update) {
                    $chat = $update['message']['chat'] ?? $update['edited_message']['chat'] ?? $update['channel_post']['chat'] ?? $update['edited_channel_post']['chat']
                        ?? $update['my_chat_member']['chat'] ?? null;

                    if (\is_array($chat) && isset($chat['id'])) {
                        $chats[(string) $chat['id']] = self::format($chat, (string) $chat['id']);
                    }
                }
            }
        } catch (\Throwable) {
            // Недоступный Telegram не должен мешать сохранению настроек.
            self::$note = Text::_('COM_DHARMAFORM_CHATS_NOTE_NETWORK');
        }

        return self::$cache[$key] = $chats;
    }

    /** @param array<string, mixed> $chat */
    private static function format(array $chat, string $fallback): string
    {
        $title = trim((string) ($chat['title'] ?? ''));

        if ($title === '') {
            $title    = trim(implode(' ', array_filter([(string) ($chat['first_name'] ?? ''), (string) ($chat['last_name'] ?? '')])));
            $username = trim((string) ($chat['username'] ?? ''));

            if ($username !== '') {
                $title .= ($title !== '' ? ' ' : '') . '@' . $username;
            }
        }

        return $title !== '' ? $title . ' (' . $fallback . ')' : $fallback;
    }
}
