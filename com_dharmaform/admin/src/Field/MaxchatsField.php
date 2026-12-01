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
use Joomla\CMS\Language\Text;
use Dharma\Component\DharmaForm\Administrator\Service\Http;

\defined('_JEXEC') or die;

/**
 * Чаты MAX для уведомлений. MAX не отдаёт список чатов бота (`GET /chats` отключён), а номер чата приходит только в
 * событиях (`bot_added`, `bot_started`, `message_created`), поэтому поле берёт чаты из последних событий через
 * `GET /updates` (работает, пока у бота нет подписки-вебхука). Номер чата или `user:номер` можно ввести вручную.
 * Токен и ответ сервера в форму и журнал не попадают.
 */
class MaxchatsField extends NotificationChatsField
{
    protected $type = 'Maxchats';

    protected const CHANNEL = 'max';

    private const API = 'https://platform-api2.max.ru';

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    public static function discoverSaved(): array
    {
        $params = ComponentHelper::getParams('com_dharmaform');
        $token = trim((string) $params->get('notify_max_token', ''));
        if ($token === '') {
            return ['chats' => [], 'message' => Text::_('COM_DHARMAFORM_TEST_NO_TOKEN')];
        }
        $chats = self::discover($token, trim((string) $params->get('notify_max_ca', '')));

        return ['chats' => $chats, 'message' => $chats ? '' : Text::_('COM_DHARMAFORM_CHATS_NOTE_EMPTY')];
    }

    /** @return array<string, string> номер чата => название */
    private static function discover(string $token, string $ca): array
    {
        $key = hash('sha256', $token);

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $chats = [];

        try {
            $response = Http::get(self::API . '/updates?limit=100&timeout=0', ['Authorization' => $token, 'Accept' => 'application/json'], 4, Http::certificateOptions($ca));
            $payload  = json_decode((string) $response->body, true);

            foreach (\is_array($payload) ? ($payload['updates'] ?? []) : [] as $update) {
                $id = $update['chat_id'] ?? ($update['message']['recipient']['chat_id'] ?? null);

                if ($id === null || (string) $id === '') {
                    continue;
                }

                $name = trim((string) ($update['user']['name'] ?? ($update['message']['sender']['name'] ?? '')));
                $chats[(string) $id] = $name !== '' ? $name . ' (' . $id . ')' : (string) $id;
            }
        } catch (\Throwable) {
            // Недоступный MAX не должен мешать сохранению настроек.
        }

        return self::$cache[$key] = $chats;
    }
}
