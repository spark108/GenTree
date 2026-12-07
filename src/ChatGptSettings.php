<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;

final class ChatGptSettings
{
    public const DEFAULTS = [
        'api_key' => '',
        'model' => 'gpt-6-luna',
        'instructions' => '',
        'skills' => [],
        'web_search' => true,
        'external_web_access' => true,
        'search_context_size' => 'medium',
        'allowed_domains' => [],
        'blocked_domains' => [],
        'reasoning_effort' => 'low',
        'max_tool_calls' => 4,
        'max_output_tokens' => 4096,
    ];
    public const MAX_INSTRUCTIONS = 4000;
    public const MAX_TOOL_CALLS = 20;
    public const MIN_OUTPUT_TOKENS = 512;
    public const MAX_OUTPUT_TOKENS = 16384;
    public const SEARCH_SIZES = ['low' => 'Малый', 'medium' => 'Средний', 'high' => 'Большой'];
    public const EFFORTS = ['none' => 'Без рассуждения', 'low' => 'Низкий', 'medium' => 'Средний', 'high' => 'Высокий'];

    public static function fromInput(array $input, string $savedKey): array
    {
        $key = self::key($input['chatgpt_api_key'] ?? '');
        $model = self::text($input['chatgpt_model'] ?? self::DEFAULTS['model'], 200, 'Модель');
        if (!preg_match('/^[a-z0-9][a-z0-9._:-]*$/iD', $model)) {
            throw new InvalidArgumentException('Укажите идентификатор модели OpenAI.');
        }
        $effort = $input['chatgpt_reasoning_effort'] ?? self::DEFAULTS['reasoning_effort'];
        $size = $input['chatgpt_search_context_size'] ?? self::DEFAULTS['search_context_size'];
        if (!is_string($effort) || !isset(self::EFFORTS[$effort]) || !is_string($size) || !isset(self::SEARCH_SIZES[$size])) {
            throw new InvalidArgumentException('Проверьте уровень рассуждения и объём материалов поиска.');
        }
        $skills = self::entries($input['chatgpt_skills'] ?? '', 10, 'Навыки OpenAI');
        foreach ($skills as $skill) {
            if (!preg_match('/^[a-z0-9_-]{1,128}(?:@[a-z0-9._-]{1,32})?$/iD', $skill)) {
                throw new InvalidArgumentException('Укажите идентификаторы навыков OpenAI в формате ID или ID@версия.');
            }
        }

        return [
            'api_key' => empty($input['chatgpt_remove_key']) ? ($key !== '' ? $key : $savedKey) : '',
            'model' => $model,
            'instructions' => self::text($input['chatgpt_instructions'] ?? '', self::MAX_INSTRUCTIONS, 'Инструкции'),
            'skills' => $skills,
            'web_search' => ($input['chatgpt_web_search'] ?? '') === '1',
            'external_web_access' => ($input['chatgpt_external_web_access'] ?? '') === '1',
            'search_context_size' => $size,
            'allowed_domains' => self::domains($input['chatgpt_allowed_domains'] ?? '', 'Разрешённые домены'),
            'blocked_domains' => self::domains($input['chatgpt_blocked_domains'] ?? '', 'Исключённые домены'),
            'reasoning_effort' => $effort,
            'max_tool_calls' => self::number($input['chatgpt_max_tool_calls'] ?? self::DEFAULTS['max_tool_calls'], 1, self::MAX_TOOL_CALLS, 'Вызовы инструментов'),
            'max_output_tokens' => self::number($input['chatgpt_max_output_tokens'] ?? self::DEFAULTS['max_output_tokens'], self::MIN_OUTPUT_TOKENS, self::MAX_OUTPUT_TOKENS, 'Токены ответа'),
        ];
    }

    public static function key(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[^\x21-\x7E]/', trim($value))) {
            throw new InvalidArgumentException('Проверьте ключ OpenAI.');
        }
        return trim($value);
    }

    private static function number(mixed $value, int $min, int $max, string $label): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) throw new InvalidArgumentException("«{$label}» должно быть числом от {$min} до {$max}.");
        return $number;
    }

    private static function domains(mixed $value, string $label): array
    {
        $domains = array_map('strtolower', self::entries($value, 100, $label));
        foreach ($domains as $domain) {
            if (!str_contains($domain, '.') || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || filter_var($domain, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException("В поле «{$label}» укажите домены без протокола и путей.");
            }
        }
        return array_values(array_unique($domains));
    }

    private static function entries(mixed $value, int $max, string $label): array
    {
        $text = self::text($value, $max * 256, $label);
        $entries = array_values(array_unique(preg_split('/[\s,]+/u', $text, flags: PREG_SPLIT_NO_EMPTY)));
        if (count($entries) > $max) throw new InvalidArgumentException("В поле «{$label}» можно указать не более {$max} значений.");
        return $entries;
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || preg_match('/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]{0,' . $limit . '}\z/uD', $value) !== 1) {
            throw new InvalidArgumentException("Проверьте поле «{$label}».");
        }
        return trim($value);
    }
}
