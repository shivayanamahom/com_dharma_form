<?php

/**
 * Dharma Form — универсальные формы для Joomla 5.2+ и 6+.
 *
 * @package    com_dharmaform
 * @copyright  (C) 2026 Dharma. Все права защищены.
 * @license    GNU General Public License версии 2 или новее; см. LICENSE.txt
 */

declare(strict_types=1);

namespace Dharma\Component\DharmaForm\Administrator\Notification;

use Dharma\Component\DharmaForm\Administrator\Forms\FormConfig;
use Dharma\Component\DharmaForm\Administrator\Service\SiteUrl;
use Dharma\Component\DharmaForm\Site\Service\FileUploader;
use Dharma\Component\DharmaForm\Site\Service\SubmissionGuard;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Event\EventInterface;

\defined('_JEXEC') or die;

/**
 * Уведомления о заявках (D42; образец — `NotificationService` Dharma Shop). Заявка рассылается событием
 * `onDharmaFormNotify` плагинам группы `dharmaformnotify`; каждый плагин сам выбирает получателей из настроек,
 * «захватывает» получателя (`claim`: один получатель канала получает заявку один раз) и записывает итог (`finish`).
 * Сбой не теряет заявку: запись остаётся в журнале со статусом «ошибка» и повторяется заданием планировщика.
 */
final class SubmissionNotificationService
{
    public const MAX_ATTEMPTS = 5;

    /** Отправка, застрявшая в статусе «отправляется» дольше этого, считается оборванной и повторяется. */
    public const STALE_MINUTES = 15;

    public const STATE_SENDING = 0;

    public const STATE_SENT = 1;

    public const STATE_FAILED = 2;

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    public static function fromContainer(): self
    {
        return new self(Factory::getContainer()->get(DatabaseInterface::class));
    }

    /**
     * Разослать заявку по каналам. Заявки-спам рассылаются, только если это разрешено настройкой `notify_spam`.
     */
    /** Если администратор настроил задачу, HTTP-запрос может оставить доставку ей. */
    public static function hasScheduledDelivery(): bool
    {
        if (!ComponentHelper::isEnabled('com_scheduler') || !PluginHelper::isEnabled('task', 'dharmaform')) {
            return false;
        }

        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()->select('id')->from($db->quoteName('#__scheduler_tasks'))
                ->where('type = ' . $db->quote('dharmaform.notify.retry'))->where('state = 1')->setLimit(1);

            return (bool) $db->setQuery($query)->loadResult();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Первая отправка берёт сохранённое задание. При сбое задача станет доступна снова. */
    public function deliverPending(int $submissionId): bool
    {
        $db = $this->db;
        $now = Factory::getDate()->toSql();
        $lease = Factory::getDate('+' . self::STALE_MINUTES . ' minutes')->toSql();
        $table = $db->quoteName('#__dharmaform_submissions');
        $db->setQuery('UPDATE ' . $table . ' SET notify_after = ' . $db->quote($lease)
            . ' WHERE id = ' . $submissionId . ' AND notify_after <= ' . $db->quote($now))->execute();
        if ($db->getAffectedRows() !== 1) {
            return false;
        }

        try {
            $this->checkMailDomain($submissionId);
        } catch (\Throwable $error) {
            Log::add('Submission mail domain check ' . $submissionId . ': ' . $error::class, Log::ERROR, 'com_dharmaform');

            return false;
        }
        if (!$this->notify($submissionId)) {
            return false;
        }

        $db->setQuery('UPDATE ' . $table . ' SET notify_after = NULL WHERE id = ' . $submissionId
            . ' AND notify_after = ' . $db->quote($lease))->execute();

        return true;
    }

    /** DNS проверяется доставщиком, прежде чем передать заявку каналам. */
    private function checkMailDomain(int $submissionId): void
    {
        $db = $this->db;
        $table = $db->quoteName('#__dharmaform_submissions');
        $row = $db->setQuery('SELECT email, is_spam, spam_score, spam_reason, mx_pending FROM ' . $table
            . ' WHERE id = ' . $submissionId . ' AND mx_pending > 0')->loadObject();
        if (!$row) {
            return;
        }

        $domain = substr((string) $row->email, strrpos((string) $row->email, '@') + 1);
        $query = $db->createQuery()->update($table)->set('mx_pending = 0')
            ->where('id = ' . $submissionId)->where('mx_pending > 0');
        if (!SubmissionGuard::hasMx($domain)) {
            $score = min(255, (int) $row->spam_score + 2);
            $reason = trim((string) $row->spam_reason . ',mx', ',');
            $query->set('spam_score = ' . $score)->set('spam_reason = ' . $db->quote(substr($reason, 0, 255)));
            if ($score >= (int) $row->mx_pending) {
                $query->set('is_spam = 1');
            }
        }
        $db->setQuery($query)->execute();
    }

    private function notify(int $submissionId, bool $retry = false): bool
    {
        try {
            $settings     = clone ComponentHelper::getParams('com_dharmaform');
            $notification = $this->build($submissionId);

            if ($notification === null || (!empty($notification->submission['is_spam']) && !$settings->get('notify_spam', 0))
                || !$settings->get('notify_new', 1)) {
                return true;
            }

            PluginHelper::importPlugin('dharmaformnotify');
            Factory::getApplication()->getDispatcher()->dispatch('onDharmaFormNotify', new Event('onDharmaFormNotify', [
                'notification' => $notification,
                'settings'     => $settings,
                'retry'        => $retry,
            ]));

            return true;
        } catch (\Throwable $error) {
            Log::add('Submission notification ' . $submissionId . ': ' . $error::class, Log::ERROR, 'com_dharmaform');

            return false;
        }
    }

    /** Плагин канала сообщает итог пробной отправки: ключ — получатель (`канал:получатель`) или сам канал, значение — `ok` или код ошибки. */
    public static function report(EventInterface $event, string $key, string $value): void
    {
        $results       = (array) $event->getArgument('results', []);
        $results[$key] = $value;
        $event->setArgument('results', $results);
    }

    /**
     * Пробное уведомление по одному каналу по сохранённым настройкам: без заявки, без записи в журнал доставок.
     *
     * @return array<string, string> получатель => `ok` или код ошибки
     */
    public function test(string $channel): array
    {
        $settings     = clone ComponentHelper::getParams('com_dharmaform');
        $notification = new SubmissionNotification(
            0,
            [
                'id' => 0, 'name' => 'Проверка', 'phone' => '', 'email' => '',
                'message' => 'Это пробное уведомление: если вы его видите, канал настроен верно.',
                'page_url' => SiteUrl::base(), 'created' => Factory::getDate()->toSql(), 'is_spam' => 0,
            ],
            [],
            [],
            ['title' => 'Проверка уведомлений', 'code' => 'test', 'params' => FormConfig::DEFAULTS],
            [],
            SiteUrl::base() . '/administrator/index.php?option=com_dharmaform&view=forms'
        );

        PluginHelper::importPlugin('dharmaformnotify');

        $event = new Event('onDharmaFormNotify', [
            'notification' => $notification,
            'settings'     => $settings,
            'retry'        => false,
            'test'         => true,
            'only'         => $channel,
            'results'      => [],
        ]);

        Factory::getApplication()->getDispatcher()->dispatch('onDharmaFormNotify', $event);

        return (array) $event->getArgument('results', []);
    }

    /** Заявки, у которых есть неотправленное или оборванное уведомление: повтор (задание планировщика). @return int сколько заявок обработано */
    public function retryDue(): int
    {
        $now   = Factory::getDate()->toSql();
        $stale = Factory::getDate('-' . self::STALE_MINUTES . ' minutes')->toSql();
        $db    = $this->db;
        $pending = $db->setQuery('SELECT id FROM ' . $db->quoteName('#__dharmaform_submissions')
            . ' WHERE notify_after <= ' . $db->quote($now) . ' ORDER BY notify_after, id', 0, 25)->loadColumn() ?: [];
        foreach ($pending as $id) {
            $this->deliverPending((int) $id);
        }

        $sql = 'SELECT DISTINCT submission_id FROM ' . $db->quoteName('#__dharmaform_deliveries')
            . ' WHERE attempts < ' . self::MAX_ATTEMPTS
            . ' AND ((state = ' . self::STATE_FAILED . ' AND (next_try IS NULL OR next_try <= ' . $db->quote($now) . '))'
            . ' OR (state = ' . self::STATE_SENDING . ' AND claimed_at < ' . $db->quote($stale) . '))'
            . ' ORDER BY submission_id';
        $ids = $db->setQuery($sql, 0, 25)->loadColumn() ?: [];
        foreach ($ids as $id) {
            $this->notify((int) $id, true);
        }

        return count($pending) + count($ids);
    }

    /**
     * Захватить получателя канала. Вне повтора запись создаётся один раз; при повторе перехватывается ошибочная или
     * оборванная запись. null — отправлять не нужно (уже отправлено или идёт).
     */
    public function claim(SubmissionNotification $message, string $channel, string $recipient, bool $retry): ?array
    {
        $key    = bin2hex(random_bytes(16));
        $hash   = hash('sha256', mb_strtolower($recipient));
        $now    = Factory::getDate()->toSql();
        $stale  = Factory::getDate('-' . self::STALE_MINUTES . ' minutes')->toSql();
        $sid   = $message->submissionId;
        $db     = $this->db;

        if ($retry) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__dharmaform_deliveries'))
                ->set($db->quoteName('state') . ' = ' . self::STATE_SENDING)
                ->set($db->quoteName('claim_key') . ' = :key')
                ->set($db->quoteName('claimed_at') . ' = :claimed')
                ->set($db->quoteName('attempts') . ' = ' . $db->quoteName('attempts') . ' + 1')
                ->set($db->quoteName('error_code') . " = ''")
                ->where($db->quoteName('submission_id') . ' = :sid')
                ->where($db->quoteName('channel') . ' = :channel')
                ->where($db->quoteName('recipient_hash') . ' = :hash')
                ->where($db->quoteName('attempts') . ' < ' . self::MAX_ATTEMPTS)
                ->where('((state = ' . self::STATE_FAILED . ' AND (next_try IS NULL OR next_try <= :due))'
                    . ' OR (state = ' . self::STATE_SENDING . ' AND claimed_at < :stale))')
                ->bind(':due', $now)
                ->bind(':claimed', $now)
                ->bind(':key', $key)
                ->bind(':sid', $sid, ParameterType::INTEGER)
                ->bind(':channel', $channel)
                ->bind(':hash', $hash)
                ->bind(':stale', $stale);
            $db->setQuery($query)->execute();
        } else {
            $query = 'INSERT IGNORE INTO ' . $db->quoteName('#__dharmaform_deliveries') . ' (submission_id, channel, recipient, recipient_hash, state, attempts, claim_key, created, claimed_at)'
                . ' VALUES (' . $sid . ', ' . $db->quote($channel) . ', ' . $db->quote(mb_substr($recipient, 0, 255)) . ', ' . $db->quote($hash) . ', ' . self::STATE_SENDING . ', 1, ' . $db->quote($key) . ', ' . $db->quote($now) . ', ' . $db->quote($now) . ')';
            $db->setQuery($query)->execute();
        }

        $row = $db->setQuery('SELECT id, attempts FROM ' . $db->quoteName('#__dharmaform_deliveries') . ' WHERE claim_key = ' . $db->quote($key) . ' AND submission_id = ' . $sid . ' AND state = ' . self::STATE_SENDING)->loadObject();

        return $row ? ['id' => (int) $row->id, 'key' => $key, 'attempts' => (int) $row->attempts] : null;
    }

    /** Записать итог отправки; при ошибке назначается время следующей попытки (всё дольше с каждой). */
    public function finish(array $claim, bool $sent, string $errorCode = ''): void
    {
        $db       = $this->db;
        $next     = $sent ? null : Factory::getDate('+' . (10 * max(1, $claim['attempts'])) . ' minutes')->toSql();
        $query    = $db->createQuery()
            ->update($db->quoteName('#__dharmaform_deliveries'))
            ->set($db->quoteName('state') . ' = ' . ($sent ? self::STATE_SENT : self::STATE_FAILED))
            ->set($db->quoteName('sent') . ' = ' . ($sent ? $db->quote(Factory::getDate()->toSql()) : 'NULL'))
            ->set($db->quoteName('next_try') . ' = ' . ($next !== null ? $db->quote($next) : 'NULL'))
            ->set($db->quoteName('error_code') . ' = ' . $db->quote(substr($errorCode, 0, 100)))
            ->where($db->quoteName('id') . ' = ' . $claim['id'])
            ->where('state = ' . self::STATE_SENDING)
            ->where('claim_key = ' . $db->quote($claim['key']));
        $db->setQuery($query)->execute();
    }

    /** Журнал отправок заявки (для вкладки «Доставка»). @return object[] */
    public function deliveries(int $submissionId): array
    {
        return $this->db->setQuery('SELECT channel, recipient, state, attempts, error_code, sent, created FROM ' . $this->db->quoteName('#__dharmaform_deliveries') . ' WHERE submission_id = ' . $submissionId . ' ORDER BY id')->loadObjectList() ?: [];
    }

    private function build(int $submissionId): ?SubmissionNotification
    {
        $db  = $this->db;
        $row = $db->setQuery(
            'SELECT s.*, f.title AS form_title, f.code AS form_code, f.params AS form_params'
            . ' FROM ' . $db->quoteName('#__dharmaform_submissions', 's')
            . ' LEFT JOIN ' . $db->quoteName('#__dharmaform_forms', 'f') . ' ON f.id = s.form_id'
            . ' WHERE s.id = ' . $submissionId
        )->loadObject();

        if (!$row) {
            return null;
        }

        $decode     = static fn (mixed $json): array => \is_string($json) && $json !== '' ? (json_decode($json, true) ?: []) : [];
        $formParams = $decode($row->form_params);
        $fields     = $decode($row->fields);
        $utm        = $decode($row->utm);
        $meta       = (int) ComponentHelper::getParams('com_dharmaform')->get('notify_meta', 1) ? $decode($row->meta) : [];
        $files      = [];

        foreach ($decode($row->files) as $file) {
            $path = \is_array($file) && isset($file['name'], $file['path']) ? FileUploader::resolve((string) $file['path'], $row->upload_directory) : null;

            if ($path !== null) {
                $files[] = ['name' => (string) $file['name'], 'path' => $path, 'size' => (int) ($file['size'] ?? 0)];
            }
        }

        return new SubmissionNotification(
            $submissionId,
            [
                'id' => $submissionId, 'name' => (string) $row->name, 'phone' => (string) $row->phone, 'email' => (string) $row->email,
                'message' => (string) $row->message, 'page_url' => (string) $row->page_url, 'created' => (string) $row->created,
                'is_spam' => (int) $row->is_spam, 'meta' => $meta,
            ],
            $fields,
            $files,
            ['title' => (string) ($row->form_title ?? ''), 'code' => (string) ($row->form_code ?? ''), 'params' => array_merge(FormConfig::DEFAULTS, $formParams)],
            array_map('strval', array_filter($utm, 'is_scalar')),
            SiteUrl::base() . '/administrator/index.php?option=com_dharmaform&task=submission.edit&id=' . $submissionId
        );
    }
}
