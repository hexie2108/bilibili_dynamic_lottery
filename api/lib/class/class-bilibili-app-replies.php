<?php

namespace bilibili_dynamic_lottery;

use CurlHandle;
use Generator;
use RuntimeException;

class Bilibili_App_Replies
{
    private const REPLY_SERVICE = 'https://grpc.biliapi.net/bilibili.main.community.reply.v1.Reply/';
    private const FINGERPRINT_URL = 'https://api.bilibili.com/x/frontend/finger/spi';
    private const REQUEST_INTERVAL_US = 800000;
    private const CHRONOLOGICAL = 2;
    private const FOLD_CARD = 2;

    private ?string $device_id = null;
    private ?CurlHandle $curl = null;

    /**
     * 通过 App 的评论列表发现折叠入口，按批返回 User_Model 所需的评论字段。
     *
     * @return Generator<int, array>
     */
    public function get_batches(int $oid, int $type): Generator
    {
        if (PHP_INT_SIZE < 8 || $oid <= 0 || $type <= 0) {
            throw new RuntimeException('无法读取 App 评论区参数');
        }

        $subject = self::message([1 => $oid, 2 => $type]);
        $threads = [];
        $seen_folds = [];
        foreach ($this->pages('MainList', $subject . self::message([9 => self::CHRONOLOGICAL]), 10, 20) as $page) {
            $replies = self::decode_replies(array_merge(
                $page[14] ?? [], $page[4] ?? [], $page[5] ?? [], $page[6] ?? [], $page[2] ?? []
            ));
            self::add_threads($replies, $threads);
            yield $replies;
            foreach ($this->folded_batches($page[27] ?? [], $subject, $seen_folds) as $folded) {
                self::add_threads($folded, $threads);
                yield $folded;
            }
        }

        foreach ($threads as $root) {
            $request = $subject . self::message([3 => $root, 7 => self::CHRONOLOGICAL]);
            foreach ($this->pages('DetailList', $request, 8, 8) as $page) {
                $root_reply = self::fields($page[3][0] ?? '');
                yield self::decode_replies($root_reply[1] ?? []);
                yield from $this->folded_batches($page[11] ?? [], $subject, $seen_folds);
            }
        }
    }

    private static function add_threads(array $replies, array &$threads): void
    {
        foreach ($replies as $reply) {
            if ($reply['rpid'] > 0 && $reply['root'] === 0 &&
                ($reply['folder']['has_folded'] || $reply['rcount'] > count($reply['replies']))) {
                $threads[$reply['rpid']] = $reply['rpid'];
            }
        }
    }

    private function folded_batches(array $cards, string $subject, array &$seen): Generator
    {
        foreach ($cards as $bytes) {
            $card = self::fields($bytes);
            if (($card[1][0] ?? 0) !== self::FOLD_CARD) {
                continue;
            }
            $fold = self::fields($card[5][0] ?? '');
            $pagination = $fold[2][0] ?? null;
            if ($pagination === null || isset($seen[$pagination])) {
                continue;
            }
            $seen[$pagination] = true;
            foreach ($this->pages('FoldList', $subject, 4, 2, $pagination) as $page) {
                yield self::decode_replies($page[1] ?? []);
            }
        }
    }

    private function pages(
        string $method,
        string $request,
        int $pagination_field,
        int $response_field,
        ?string $pagination = null
    ): Generator {
        $initial_page = self::fields($pagination ?? '');
        $page_size = $initial_page[1][0] ?? null;
        $initial_offset = $initial_page[2][0] ?? '';
        $seen_offsets = $initial_offset === '' ? [] : [$initial_offset => true];
        do {
            // 第一页原样转发折叠卡片提供的 FeedPagination。
            $body = $request . ($pagination === null ? '' : self::message([$pagination_field => $pagination]));
            $page = $this->request($method, $body);
            yield $page;

            if ($method !== 'FoldList' && (self::fields($page[1][0] ?? '')[4][0] ?? 0) === 1) {
                return;
            }
            $offset = self::fields($page[$response_field][0] ?? '')[1][0] ?? '';
            if ($offset === '') {
                return;
            }
            if (isset($seen_offsets[$offset])) {
                throw new RuntimeException('B 站重复返回相同的 App 评论游标');
            }
            $seen_offsets[$offset] = true;
            $page_fields = $page_size === null ? [2 => $offset] : [1 => $page_size, 2 => $offset];
            $pagination = self::message($page_fields);
        } while (true);
    }

    private static function decode_replies(array $messages): array
    {
        return array_map(static function (string $bytes): array {
            $reply = self::fields($bytes);
            $member = self::fields($reply[13][0] ?? '');
            $control = self::fields($reply[14][0] ?? '');
            return [
                'rpid' => $reply[2][0] ?? 0,
                'root' => $reply[6][0] ?? 0,
                'ctime' => $reply[10][0] ?? 0,
                'rcount' => $reply[11][0] ?? 0,
                'content' => ['message' => self::fields($reply[12][0] ?? '')[1][0] ?? ''],
                'folder' => ['has_folded' => ($control[10][0] ?? 0) === 1],
                'member' => [
                    'mid' => $member[1][0] ?? $reply[5][0] ?? 0,
                    'uname' => $member[2][0] ?? '',
                    'avatar' => $member[4][0] ?? '',
                    'level_info' => ['current_level' => $member[5][0] ?? 0],
                    'pendant' => ['image_enhance' => $member[11][0] ?? ''],
                    'vip' => ['label' => ['text' => $member[23][0] ?? '', 'label_theme' => $member[24][0] ?? '']],
                ],
                'replies' => self::decode_replies($reply[1] ?? []),
            ];
        }, $messages);
    }

    protected function request(string $method, string $message): array
    {
        if (!(curl_version()['features'] & CURL_VERSION_HTTP2)) {
            throw new RuntimeException('服务器的 PHP cURL 缺少 HTTP/2 支持');
        }
        if ($this->device_id === null) {
            [$body, $status] = $this->transfer(self::FINGERPRINT_URL);
            $guest = json_decode($body, true);
            $device_id = $guest['data']['b_3'] ?? null;
            if ($status !== 200 || !is_string($device_id) ||
                !preg_match('/\A[A-Za-z0-9-]+\z/', $device_id)) {
                throw new RuntimeException('未能初始化 B 站 App 访客请求');
            }
            $this->device_id = $device_id;
        }

        $grpc_status = null;
        [$frame, $http_status, $content_type] = $this->transfer(self::REPLY_SERVICE . $method, [
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => pack('CN', 0, strlen($message)) . $message,
            CURLOPT_HTTPHEADER => self::guest_headers($this->device_id),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$grpc_status): int {
                if (preg_match('/^grpc-status:\s*(\d+)/i', $line, $parts)) {
                    $grpc_status = (int) $parts[1];
                }
                return strlen($line);
            },
        ]);
        // 根评论可能在扫描过程中被删除。
        if ($method === 'DetailList' && ($http_status === 404 || ($http_status === 200 && $grpc_status === 5))) {
            return [];
        }
        if ($http_status !== 200 || ($grpc_status !== null && $grpc_status !== 0)) {
            throw new RuntimeException("B 站 App 评论请求失败（HTTP {$http_status}，gRPC " . ($grpc_status ?? '无') . '）');
        }

        $mime = trim(explode(';', $content_type, 2)[0]);
        if (!in_array($mime, ['application/grpc', 'application/grpc+proto'], true) || strlen($frame) < 5) {
            throw new RuntimeException('B 站 App 评论响应缺少有效消息');
        }
        $header = unpack('Ccompressed/Nlength', $frame);
        if ($header['length'] !== strlen($frame) - 5 || $header['compressed'] > 1) {
            throw new RuntimeException('B 站 App 评论消息帧不完整');
        }
        $payload = substr($frame, 5);
        if ($header['compressed'] === 1) {
            $payload = @gzdecode($payload);
            if ($payload === false) {
                throw new RuntimeException('无法解压 B 站 App 评论消息');
            }
        }
        return self::fields($payload);
    }

    protected function transfer(string $url, array $options = []): array
    {
        usleep(self::REQUEST_INTERVAL_US);
        // 重用同一连接的同时，清除上一页的请求参数和回调。
        if ($this->curl === null) {
            $this->curl = curl_init();
        }
        $curl = $this->curl;
        curl_reset($curl);
        curl_setopt_array($curl, $options + [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => Curl_Manager::USER_AGENT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($curl);
        if ($body === false) {
            throw new RuntimeException('连接 B 站 App 评论服务失败: ' . curl_error($curl));
        }
        return [$body, (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE)];
    }

    private static function guest_headers(string $device_id): array
    {
        $client = 'android_hd';
        $build = 2001100;
        $trace = bin2hex(random_bytes(16));
        $locale = self::message([1 => 'zh', 2 => 'Hans', 3 => 'CN']);
        return [
            'content-type: application/grpc',
            'te: trailers',
            'grpc-accept-encoding: gzip,identity',
            'buvid: ' . $device_id,
            'x-bili-mid: 0',
            'x-bili-trace-id: ' . $trace . ':' . substr($trace, 16) . ':0:0',
            'x-bili-network-bin: CAE=',
            'x-bili-locale-bin: ' . base64_encode(self::message([1 => $locale, 2 => $locale, 4 => 'Asia/Shanghai'])),
            'x-bili-fawkes-req-bin: ' . base64_encode(self::message([1 => $client, 2 => 'prod', 3 => substr($trace, 0, 8)])),
            'x-bili-metadata-bin: ' . base64_encode(self::message([
                2 => $client, 3 => 'android', 4 => $build, 5 => 'master', 6 => $device_id, 7 => 'android',
            ])),
            'x-bili-device-bin: ' . base64_encode(self::message([
                1 => 5, 2 => $build, 3 => $device_id, 4 => $client, 5 => 'android', 7 => 'master',
                8 => 'android', 9 => 'android', 10 => '15', 13 => '2.0.1',
            ])),
        ];
    }

    private static function message(array $fields): string
    {
        $buffer = '';
        foreach ($fields as $id => $value) {
            if (is_int($value)) {
                $buffer .= self::varint($id << 3) . self::varint($value);
            } else {
                $buffer .= self::varint(($id << 3) | 2) . self::varint(strlen($value)) . $value;
            }
        }
        return $buffer;
    }

    private static function varint(int $value): string
    {
        $bytes = '';
        while ($value > 127) {
            $bytes .= chr(($value & 127) | 128);
            $value >>= 7;
        }
        return $bytes . chr($value);
    }

    private static function read_varint(string $bytes, int &$position): int
    {
        $value = 0;
        for ($shift = 0; $shift < 64 && isset($bytes[$position]); $shift += 7) {
            $byte = ord($bytes[$position++]);
            if ($shift === 63 && $byte > 1) {
                break;
            }
            $value |= ($byte & 127) << $shift;
            if ($byte < 128) {
                return $value;
            }
        }
        throw new RuntimeException('B 站 App 评论消息包含无效的 Protobuf 整数');
    }

    private static function fields(string $bytes): array
    {
        $fields = [];
        $position = 0;
        $size = strlen($bytes);
        while ($position < $size) {
            $tag = self::read_varint($bytes, $position);
            $id = $tag >> 3;
            $wire = $tag & 7;
            if ($id <= 0) {
                throw new RuntimeException('B 站 App 评论消息包含无效的 Protobuf 字段');
            }
            if ($wire === 0) {
                $fields[$id][] = self::read_varint($bytes, $position);
                continue;
            }
            $length = match ($wire) {
                1 => 8,
                2 => self::read_varint($bytes, $position),
                5 => 4,
                default => -1,
            };
            if ($length < 0 || $length > $size - $position) {
                throw new RuntimeException('B 站 App 评论消息字段长度无效');
            }
            if ($wire === 2) {
                $fields[$id][] = substr($bytes, $position, $length);
            }
            $position += $length;
        }
        return $fields;
    }
}
