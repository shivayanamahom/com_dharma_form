<?php

/**
 * Dharma Form — универсальные формы для Joomla 5.2+ и 6+.
 *
 * @package    pkg_dharma_form
 * @copyright  (C) 2026 Dharma. Все права защищены.
 * @license    GNU General Public License версии 2 или новее; см. LICENSE.txt
 */

declare(strict_types=1);

namespace Dharma\Plugin\System\DharmaForm\Extension;

use Dharma\Component\DharmaForm\Site\Helper\FormAssets;
use Dharma\Component\DharmaForm\Site\Helper\FormButton;
use Dharma\Component\DharmaForm\Site\Service\FormService;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

/**
 * Формы на любой странице без модулей: подключает скрипт, если у опубликованных форм есть класс-открыватель или
 * автопоявление для этой страницы, и заменяет шорткод `{dharmaform код}` в материалах на форму.
 */
final class DharmaForm extends CMSPlugin implements SubscriberInterface
{
    protected $allowLegacyListeners = false;

    public static function getSubscribedEvents(): array
    {
        return ['onBeforeCompileHead' => 'onBeforeCompileHead', 'onContentPrepare' => 'onContentPrepare', 'onAfterRender' => 'onAfterRender'];
    }

    public function onBeforeCompileHead(Event $event): void
    {
        $app = $this->getApplication();

        // Страница настроек компонента (её открывает com_config): без боковой колонки со списком всех компонентов.
        if ($app->isClient('administrator')) {
            $input = $app->getInput();

            if ($input->getCmd('option') === 'com_config' && $input->getCmd('view') === 'component' && $input->getCmd('component') === 'com_dharmaform' && $app->getDocument() instanceof HtmlDocument) {
                $app->getDocument()->getWebAssetManager()->addInlineStyle('#component-form #sidebar{display:none}#component-form #config{flex:0 0 100%;max-width:100%;width:100%}');
            }

            return;
        }

        if (!$app->isClient('site') || !$app->getDocument() instanceof HtmlDocument || $app->getInput()->getCmd('format', 'html') !== 'html') {
            return;
        }

        $service = new FormService();

        $hasInline = $service->hasInlineForms()
            && ((int) $app->get('caching', 0) > 0 || \Joomla\CMS\Plugin\PluginHelper::isEnabled('system', 'cache'));
        if ($hasInline || $service->triggers() || $service->autoPopups(FormAssets::currentPath())) {
            FormAssets::enable();
        }
    }

    public function onAfterRender(Event $event): void
    {
        $app = $this->getApplication();
        if ($app->isClient('site') && $app->getDocument() instanceof HtmlDocument && str_contains($app->getBody(), 'data-dharmaform-root=')) {
            $app->setHeader('Cache-Control', 'private, no-store', true);
        }
    }

    public function onContentPrepare(Event $event): void
    {
        if (!$this->getApplication()->isClient('site')) {
            return;
        }

        $item = method_exists($event, 'getItem') ? $event->getItem() : $event->getArgument('1');

        if (!\is_object($item) || !isset($item->text) || !\is_string($item->text) || !str_contains($item->text, '{dharmaform')) {
            return;
        }

        $item->text = (string) preg_replace_callback('~\{dharmaform\s+([A-Za-z0-9._-]+)(?:\s+text=(?:"([^"]*)"|&quot;(.*?)&quot;))?\s*\}~', static function (array $m): string {
            $form = (new FormService())->byCode($m[1], true);

            if ($form === null) {
                return '';
            }

            // Всплывающая форма в месте шорткода — кнопка, которая её открывает; обычная — сама форма.
            if ($form['params']['display'] === 'popup') {
                $label = html_entity_decode(($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return FormButton::render($m[1], $label !== '' ? $label : (string) $form['title']);
            }

            FormAssets::enable(true);

            return LayoutHelper::render('dharmaform.form', ['form' => $form, 'inline' => true, 'title' => (string) $form['params']['modal_title']], JPATH_SITE . '/components/com_dharmaform/layouts');
        }, $item->text);
    }
}
