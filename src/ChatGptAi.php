<?php

declare(strict_types=1);

namespace GenTree;

use RuntimeException;

final class ChatGptAi
{
    private const API_URL = 'https://api.openai.com/v1';

    /** @return list<string> */
    public function models(string $key): array
    {
        $response = AiHttp::request(self::API_URL . '/models', 12, key: $key);
        if (in_array($response['status'], [401, 403], true)) {
            throw new RuntimeException('Проверьте ключ и разрешение на просмотр списка моделей (List models).');
        }
        if ($response['status'] !== 200 || !is_array($response['data']['data'] ?? null)) {
            throw new RuntimeException('OpenAI не вернул список моделей.');
        }
        $models = [];
        foreach ($response['data']['data'] as $model) {
            $id = $model['id'] ?? '';
            if (is_string($id) && preg_match('/^[a-z0-9][a-z0-9._:-]{0,199}$/iD', $id)) {
                $models[] = $id;
            }
        }
        $models = array_values(array_unique($models));
        natcasesort($models);
        return array_values($models);
    }

    /** @return array{text: string, sources: array} */
    public function complete(array $settings, string $instructions, string $input): array
    {
        $request = [
            'model' => $settings['model'],
            'instructions' => $instructions,
            'input' => $input,
            'store' => false,
            'text' => ['format' => ['type' => 'json_object']],
            'reasoning' => ['effort' => $settings['reasoning_effort']],
            'max_output_tokens' => $settings['max_output_tokens'],
        ];
        $tools = [];
        if ($settings['web_search']) {
            $search = [
                'type' => 'web_search',
                'external_web_access' => $settings['external_web_access'],
                'search_context_size' => $settings['search_context_size'],
            ];
            $filters = array_filter([
                'allowed_domains' => $settings['allowed_domains'],
                'blocked_domains' => $settings['blocked_domains'],
            ]);
            if ($filters) $search['filters'] = $filters;
            $tools[] = $search;
            $request['tool_choice'] = 'required';
            $request['include'] = ['web_search_call.action.sources'];
        }
        if ($settings['skills']) {
            $tools[] = [
                'type' => 'shell',
                'environment' => [
                    'type' => 'container_auto',
                    'network_policy' => ['type' => 'disabled'],
                    'skills' => array_map(static function (string $reference): array {
                        [$id, $version] = array_pad(explode('@', $reference, 2), 2, '');
                        $skill = ['type' => 'skill_reference', 'skill_id' => $id];
                        if ($version !== '') $skill['version'] = $version;
                        return $skill;
                    }, $settings['skills']),
                ],
            ];
        }
        if ($tools) {
            $request['tools'] = $tools;
            $request['max_tool_calls'] = $settings['max_tool_calls'];
        }

        $response = AiHttp::request(self::API_URL . '/responses', 90, $request, $settings['api_key']);
        if ($response['status'] !== 200) {
            throw new RuntimeException(match ($response['status']) {
                401, 403 => 'OpenAI отказал в доступе. Проверьте ключ, право на Responses API и доступ к выбранной модели.',
                429 => 'OpenAI отклонил запрос из-за квоты или лимита. Проверьте баланс и лимиты API.',
                default => "OpenAI вернул ошибку HTTP {$response['status']}. Проверьте совместимость модели с выбранными инструментами.",
            });
        }
        return $this->readResponse($response['data'], $settings);
    }

    private function readResponse(array $response, array $settings): array
    {
        if (($response['incomplete_details']['reason'] ?? '') === 'max_output_tokens') {
            throw new RuntimeException('Ответ ChatGPT достиг лимита токенов. Увеличьте лимит или запросите меньше полей.');
        }
        if (($response['status'] ?? '') !== 'completed' || !is_array($response['output'] ?? null)) {
            throw new RuntimeException('OpenAI не завершил запрос.');
        }

        $searched = false;
        $sources = [];
        $citations = [];
        $parts = [];
        foreach ($response['output'] as $item) {
            if (($item['type'] ?? '') === 'web_search_call' && ($item['status'] ?? '') === 'completed') {
                $searched = true;
                foreach (($item['action']['sources'] ?? []) as $source) {
                    $this->addSource($sources, $source, $settings);
                }
            }
            if (($item['type'] ?? '') !== 'message' || ($item['role'] ?? '') !== 'assistant'
                || ($item['phase'] ?? '') === 'commentary') continue;
            foreach (($item['content'] ?? []) as $content) {
                if (($content['type'] ?? '') === 'refusal') {
                    throw new RuntimeException('ChatGPT не смог выполнить этот запрос.');
                }
                if (($content['type'] ?? '') !== 'output_text' || !is_string($content['text'] ?? null)) continue;
                $parts[] = $content['text'];
                foreach (($content['annotations'] ?? []) as $annotation) {
                    if (($annotation['type'] ?? '') === 'url_citation') {
                        $this->addSource($citations, $annotation, $settings);
                    }
                }
            }
        }

        return [
            'text' => implode('', $parts),
            'sources' => $settings['web_search'] && $searched ? $citations + $sources : [],
        ];
    }

    private function addSource(array &$sources, array $source, array $settings): void
    {
        $url = $source['url'] ?? null;
        if (!is_string($url) || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) return;
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if ($host === '' || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) return;
        if (self::matchesDomain($host, $settings['blocked_domains'])
            || ($settings['allowed_domains'] && !self::matchesDomain($host, $settings['allowed_domains']))) return;
        $title = $source['title'] ?? '';
        $sources[$url] = ['title' => is_string($title) && trim($title) !== '' ? $title : $host, 'url' => $url];
    }

    private static function matchesDomain(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) return true;
        }
        return false;
    }
}
