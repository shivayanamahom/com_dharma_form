<?php

declare(strict_types=1);

namespace Dharma\Component\DharmaForm\Administrator\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\ListField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;

\defined('_JEXEC') or die;

/** Запрос к Bot API выполняется только по кнопке. Сохранённые чаты доступны без сети. */
abstract class NotificationChatsField extends ListField
{
    protected const CHANNEL = '';

    protected function getOptions(): array
    {
        $options = parent::getOptions();
        foreach ((array) $this->value as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $options[] = HTMLHelper::_('select.option', $id, $id);
            }
        }

        return $options;
    }

    protected function getInput(): string
    {
        $input = parent::getInput();
        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.admin', 'com_dharmaform')) {
            return $input;
        }
        $assets = $app->getDocument()->getWebAssetManager();
        $assets->getRegistry()->addExtensionRegistryFile('com_dharmaform');
        $assets->useScript('com_dharmaform.notify-test');
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        return $input . '<button type="button" class="btn btn-outline-secondary mt-2" data-dharmaform-chats'
            . ' data-field="' . $esc($this->id) . '" data-channel="' . static::CHANNEL . '"'
            . ' data-token="' . $esc(Session::getFormToken()) . '">'
            . $esc(Text::_('COM_DHARMAFORM_CHATS_LOAD')) . '</button>'
            . '<div class="form-text" data-dharmaform-chats-result role="status" aria-live="polite"></div>';
    }
}
