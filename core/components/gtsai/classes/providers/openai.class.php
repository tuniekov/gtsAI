<?php

/**
 * OpenAI-совместимый протокол (chat/completions). Нужен, чтобы можно было
 * подключить любой совместимый шлюз, не переписывая виджет.
 *
 * Отличия от Anthropic, из которых растёт весь код ниже:
 *   - системный промпт не отдельное поле, а первое сообщение role: system;
 *   - дельты лежат в choices[0].delta.content;
 *   - конец стрима — литерал [DONE], а не событие;
 *   - аргументы инструментов приходят кусками в tool_calls[].function.arguments.
 */
class gtsAIProviderOpenAI extends gtsAIProvider
{
    /** Собираемые на лету вызовы инструментов: index → ['id','name','json'] */
    protected $tools = [];

    public function url()
    {
        return rtrim($this->conn['base_url'], '/') . '/v1/chat/completions';
    }

    public function headers()
    {
        return [
            'content-type: application/json',
            'authorization: Bearer ' . $this->conn['api_key'],
        ];
    }

    public function body(array $req, $stream = false)
    {
        $messages = $this->convertMessages($req['messages']);
        if (!empty($req['system'])) {
            $system = $req['system'] . (!empty($req['system_context']) ? "\n\n" . $req['system_context'] : '');
            array_unshift($messages, ['role' => 'system', 'content' => $system]);
        }
        $body = [
            'model'      => $req['model'],
            'max_tokens' => !empty($req['max_tokens']) ? (int)$req['max_tokens'] : 16000,
            'messages'   => $messages,
        ];
        if (!empty($req['tools'])) {
            // Описания инструментов у нас в анропиковском виде — переводим.
            $body['tools'] = array_map(function ($t) {
                return [
                    'type'     => 'function',
                    'function' => [
                        'name'        => $t['name'],
                        'description' => isset($t['description']) ? $t['description'] : '',
                        'parameters'  => isset($t['input_schema']) ? $t['input_schema'] : new stdClass(),
                    ],
                ];
            }, $req['tools']);
        }
        if ($stream) {
            $body['stream'] = true;
            // Иначе расход токенов в стриме не приходит вообще.
            $body['stream_options'] = ['include_usage' => true];
        }
        return $body;
    }

    protected function convertMessages(array $messages)
    {
        $converted = [];
        foreach ($messages as $message) {
            if (!is_array($message['content'])) {
                $converted[] = $message;
                continue;
            }

            $parts = [];
            $calls = [];
            $toolImages = [];
            foreach ($message['content'] as $block) {
                switch ($block['type']) {
                    case 'tool_use':
                        $calls[] = [
                            'id' => $block['id'],
                            'type' => 'function',
                            'function' => [
                                'name' => $block['name'],
                                'arguments' => json_encode((object)$block['input'], JSON_UNESCAPED_UNICODE),
                            ],
                        ];
                        break;
                    case 'tool_result':
                        // У Anthropic в ответе инструмента бывают картинки, а
                        // сообщение role: tool в OpenAI - только текст. Текст
                        // оставляем в нём, картинки - следом сообщением user.
                        $content = $block['content'];
                        if (is_array($content)) {
                            $texts = [];
                            foreach ($content as $part) {
                                if ($part['type'] === 'text') $texts[] = $part['text'];
                                if ($part['type'] === 'image') {
                                    $toolImages[] = [
                                        'type' => 'image_url',
                                        'image_url' => ['url' => 'data:' . $part['source']['media_type'] . ';base64,' . $part['source']['data']],
                                    ];
                                }
                            }
                            $content = implode("\n", $texts);
                        }
                        $converted[] = [
                            'role' => 'tool',
                            'tool_call_id' => $block['tool_use_id'],
                            'content' => $content,
                        ];
                        break;
                    case 'text':
                        $parts[] = $block;
                        break;
                    case 'image':
                        $source = $block['source'];
                        $parts[] = [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:' . $source['media_type'] . ';base64,' . $source['data']],
                        ];
                        break;
                }
            }
            if ($parts || $calls) {
                $content = $parts;
                if (!$parts || !in_array('image_url', array_column($parts, 'type'), true)) {
                    $content = implode("\n", array_column($parts, 'text'));
                }
                $out = ['role' => $message['role'], 'content' => $content];
                if ($calls) $out['tool_calls'] = $calls;
                $converted[] = $out;
            }
            if ($toolImages) {
                array_unshift($toolImages, ['type' => 'text', 'text' => 'Картинки из ответа инструмента:']);
                $converted[] = ['role' => 'user', 'content' => $toolImages];
            }
        }
        return $converted;
    }

    protected function mapEvent($event, array $data)
    {
        $out = [];

        if (isset($data['usage']) && is_array($data['usage'])) {
            $u = $data['usage'];
            $out[] = $this->noteUsage(
                isset($u['prompt_tokens']) ? $u['prompt_tokens'] : 0,
                isset($u['completion_tokens']) ? $u['completion_tokens'] : 0
            );
        }

        $choice = isset($data['choices'][0]) ? $data['choices'][0] : [];
        $delta  = isset($choice['delta']) ? $choice['delta'] : [];

        if (!empty($delta['content'])) {
            $out[] = ['type' => 'delta', 'text' => $delta['content']];
        }

        foreach (isset($delta['tool_calls']) ? $delta['tool_calls'] : [] as $call) {
            $i = isset($call['index']) ? (int)$call['index'] : 0;
            if (!isset($this->tools[$i])) {
                $this->tools[$i] = ['id' => '', 'name' => '', 'json' => ''];
            }
            if (!empty($call['id']))                     $this->tools[$i]['id']    = $call['id'];
            if (!empty($call['function']['name']))       $this->tools[$i]['name']  = $call['function']['name'];
            if (isset($call['function']['arguments']))   $this->tools[$i]['json'] .= $call['function']['arguments'];
        }

        $finish = isset($choice['finish_reason']) ? $choice['finish_reason'] : '';
        if ($finish) {
            foreach ($this->tools as $t) {
                $input = json_decode($t['json'] === '' ? '{}' : $t['json'], true);
                $out[] = [
                    'type'  => 'tool',
                    'id'    => $t['id'],
                    'name'  => $t['name'],
                    'input' => is_array($input) ? $input : [],
                    'broken' => !is_array($input),
                ];
            }
            $this->tools = [];
            $out[] = ['type' => 'stop_reason', 'stop_reason' => $finish];
        }

        return $out;
    }

    protected function mapResponse(array $json)
    {
        $out = [];
        if (isset($json['usage'])) {
            $u = $json['usage'];
            $out[] = $this->noteUsage(
                isset($u['prompt_tokens']) ? $u['prompt_tokens'] : 0,
                isset($u['completion_tokens']) ? $u['completion_tokens'] : 0
            );
        }
        $msg = isset($json['choices'][0]['message']) ? $json['choices'][0]['message'] : [];
        if (!empty($msg['content'])) {
            $out[] = ['type' => 'delta', 'text' => $msg['content']];
        }
        foreach (isset($msg['tool_calls']) ? $msg['tool_calls'] : [] as $call) {
            $input = json_decode(isset($call['function']['arguments']) ? $call['function']['arguments'] : '{}', true);
            $out[] = [
                'type'  => 'tool',
                'id'    => isset($call['id']) ? $call['id'] : '',
                'name'  => isset($call['function']['name']) ? $call['function']['name'] : '',
                'input' => is_array($input) ? $input : [],
            ];
        }
        $out[] = [
            'type'        => 'done',
            'stop_reason' => isset($json['choices'][0]['finish_reason']) ? $json['choices'][0]['finish_reason'] : '',
        ];
        return $out;
    }
}
