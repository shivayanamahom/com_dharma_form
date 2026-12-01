<?php

declare(strict_types=1);

namespace Dharma\Component\DharmaForm\Administrator\Forms;

\defined('_JEXEC') or die;

/** Поля новой заявки по служебному имени. Старый формат хранит значения по подписи. */
final class SubmissionFields
{
    /** @return array<string, array{label: string, value: string, primary: bool}> */
    public static function read(array $fields): array
    {
        $result = [];
        foreach ($fields as $key => $field) {
            if (is_array($field) && isset($field['label'], $field['value']) && is_scalar($field['value'])) {
                $result['field:' . $key] = ['label' => (string) $field['label'], 'value' => (string) $field['value'], 'primary' => !empty($field['primary'])];
            } elseif (is_scalar($field)) {
                $result['legacy:' . $key] = ['label' => (string) $key, 'value' => (string) $field, 'primary' => false];
            }
        }

        return $result;
    }

    /** Значения для уведомлений, включая поля с повторяющейся подписью. */
    public static function values(array $fields, bool $includePrimary = true): array
    {
        $result = [];
        foreach (self::read($fields) as $field) {
            if (!$includePrimary && $field['primary']) {
                continue;
            }
            $label = $field['label'];
            $suffix = 2;
            while (array_key_exists($label, $result)) {
                $label = $field['label'] . ' (' . $suffix++ . ')';
            }
            $result[$label] = $field['value'];
        }

        return $result;
    }
}
