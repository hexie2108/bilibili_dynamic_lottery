<?php

namespace bilibili_dynamic_lottery;

if (PHP_SAPI !== 'cli') {
    exit;
}

set_include_path(__DIR__ . '/fixtures');
require_once __DIR__ . '/../autoload.php';
set_error_handler(static function ($level, $message, $file, $line) {
    throw new \AssertionError("$message in $file:$line");
});

const OID = 1278941190219104273;
const ROOT = 290000000001;
const PREVIEW = 290000000002;
const PINNED = 290000000003;
const FOLDED = 290000000004;
const FOLDED_2 = 290000000005;
const CHILD = 290000000006;
const FOLDED_CHILD = 290000000007;

class Curl_Manager
{
    public const USER_AGENT = 'folded-comments test';
    public static array $web_pages = [];
    public static int $comment_type = 1;

    public static function get_json($url, $query = [])
    {
        if ($url === Bilibili_Api::GET_VIDEO_DETAIL) {
            return ['data' => ['aid' => OID, 'stat' => ['reply' => 7]]];
        }
        if ($url === Bilibili_Api::GET_DYNAMIC_DETAIL) {
            return ['data' => ['item' => [
                'basic' => ['comment_id_str' => (string) OID, 'comment_type' => 11],
                'modules' => ['module_stat' => ['comment' => ['count' => 7]]],
            ]]];
        }
        if ($url === Bilibili_Api::GET_WBI_KEYS) {
            return ['data' => ['wbi_img' => [
                'img_url' => 'https://example.com/' . str_repeat('a', 32) . '.png',
                'sub_url' => 'https://example.com/' . str_repeat('b', 32) . '.png',
            ]]];
        }
        same(Bilibili_Api::GET_COMMENT_LIST, $url, 'Web 评论接口');
        same((string) OID, (string) $query['oid'], '网页评论区 ID');
        same(self::$comment_type, $query['type'], '网页评论区类型');
        $page = array_shift(self::$web_pages);
        same(true, is_array($page), '网页分页次数');
        same($page['offset'], $query['pagination_str'] ?? null, '网页翻页参数');
        return ['data' => $page['data']];
    }
}

// 避免回归测试等待网页请求的实际间隔。
function sleep($seconds)
{
    return 0;
}

final class App_Fixture extends Bilibili_App_Replies
{
    public function __construct(private array $exchanges)
    {
    }

    protected function transfer(string $url, array $options = []): array
    {
        if ($url === 'https://api.bilibili.com/x/frontend/finger/spi') {
            same([], $options, '访客设备请求参数');
            return ['{"data":{"b_3":"TEST-DEVICE"}}', 200, 'application/json'];
        }

        $exchange = array_shift($this->exchanges);
        same(true, is_array($exchange), 'App 请求次数');
        [$method, $request, $response, $status] = $exchange;
        same('https://grpc.biliapi.net/bilibili.main.community.reply.v1.Reply/' . $method, $url, 'App 接口地址');
        same(frame($request), $options[CURLOPT_POSTFIELDS], $method . ' 请求帧');
        same(true, in_array('x-bili-mid: 0', $options[CURLOPT_HTTPHEADER], true), '访客身份');
        foreach ($options[CURLOPT_HTTPHEADER] as $header) {
            same(0, preg_match('/^(cookie|authorization):/i', $header), 'App 请求不发送网页登录凭据');
        }
        ($options[CURLOPT_HEADERFUNCTION])(null, "grpc-status: $status\r\n");
        return [$response, 200, 'application/grpc+proto'];
    }

    public function check_complete(): void
    {
        same([], $this->exchanges, '已收到所有预期的 App 请求');
    }
}

function same($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new \AssertionError($label . '，预期 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true));
    }
}

function varint(int $value): string
{
    $result = '';
    do {
        $byte = $value & 127;
        $value >>= 7;
        $result .= chr($byte + ($value > 0 ? 128 : 0));
    } while ($value > 0);
    return $result;
}

function pb(int $field, int|string $value): string
{
    if (is_int($value)) {
        return varint(8 * $field) . varint($value);
    }
    return varint(8 * $field + 2) . varint(strlen($value)) . $value;
}

function frame(string $payload, bool $compressed = false): string
{
    $body = $compressed ? gzencode($payload) : $payload;
    return chr((int) $compressed) . pack('N', strlen($body)) . $body;
}

function reply(int $id, string $message, int $root = 0): string
{
    return pb(2, $id) . pb(5, 42) . pb(6, $root)
        . pb(10, 1700000000) . pb(12, pb(1, $message)) . pb(13, pb(1, 42) . pb(2, '访客'));
}

function card(string $pagination): string
{
    return pb(1, 2) . pb(5, pb(2, $pagination));
}

function web_row(int $id, string $message, array $children = []): array
{
    return [
        'rpid' => $id, 'content' => ['message' => $message],
        'member' => ['mid' => 42, 'uname' => '网页用户'], 'replies' => $children,
    ];
}

function web_page(?array $replies, ?string $offset = null, array $pinned = [], ?string $next = null): array
{
    return [
        'offset' => $offset,
        'data' => [
            'cursor' => [
                'is_end' => $next === null,
                'all_count' => 7,
                'pagination_reply' => ['next_offset' => $next],
            ],
            'replies' => $replies,
            'top_replies' => $pinned,
        ],
    ];
}

function run_case(array $web, array $app, array $expected_ids, bool $incomplete = false, int $comment_type = 1): array
{
    Curl_Manager::$web_pages = $web;
    Curl_Manager::$comment_type = $comment_type;
    $fixture = new App_Fixture($app);
    $service = new Comment_List_Service(null, $fixture);
    $file = $service->get_comment_list($comment_type === 1 ? 'BV1uK411Y7zq' : '1278941190219104274');
    rewind($file);
    $rows = json_decode(stream_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    fclose($file);
    same($expected_ids, array_column($rows, 'reply_id'), '抽奖名单的评论 ID 与顺序');
    same($incomplete, $service->app_comments_incomplete(), '名单不完整标记');
    same([], Curl_Manager::$web_pages, '已读取所有网页评论页');
    $fixture->check_complete();
    return $rows;
}

$subject = pb(1, OID) . pb(2, 1);
$main = $subject . pb(9, 2);
$fold_page = pb(1, 20) . pb(2, 'main-fold') . pb(8, 'opaque');
$detail_fold_page = pb(1, 10) . pb(2, 'detail-fold');
$root = reply(ROOT, 'App 主楼') . pb(11, 1) . pb(14, pb(10, 1)) . pb(1, reply(PREVIEW, 'App 回复', ROOT));
$main_response = frame(pb(14, $root) . pb(27, card($fold_page)) . pb(20, pb(1, 'app-next')));
$fold_response = frame(pb(1, reply(FOLDED, '折叠评论')), true);
$pinned = web_row(PINNED, '网页置顶');
$web_root = web_row(ROOT, '网页主楼', [web_row(PREVIEW, '网页回复')]);

$rows = run_case(
    [web_page([$web_root], null, [$pinned], 'web-next'), web_page([$pinned], '{"offset":"web-next"}')],
    [
        ['MainList', $main, $main_response, 0],
        ['FoldList', $subject . pb(4, $fold_page),
            frame(pb(1, reply(FOLDED, '折叠评论')) . pb(1, reply(PINNED, 'App 置顶')) . pb(2, pb(1, 'fold-next')), true), 0],
        ['FoldList', $subject . pb(4, pb(1, 20) . pb(2, 'fold-next')), frame(pb(1, reply(FOLDED_2, '第二页折叠评论'))), 0],
        ['MainList', $main . pb(10, pb(2, 'app-next')),
            frame(pb(1, pb(4, 1)) . pb(2, reply(PINNED, 'App 置顶') . pb(11, 1)) . pb(27, card($fold_page))), 0],
        ['DetailList', $subject . pb(3, ROOT) . pb(7, 2),
            frame(pb(3, pb(1, reply(PREVIEW, 'App 回复', ROOT)) . pb(1, reply(CHILD, '楼中楼回复', ROOT)))
                . pb(11, card($detail_fold_page))), 0],
        ['FoldList', $subject . pb(4, $detail_fold_page),
            frame(pb(1, reply(FOLDED_CHILD, '楼中楼折叠回复', ROOT))), 0],
        ['DetailList', $subject . pb(3, PINNED) . pb(7, 2), '', 5],
    ],
    [ROOT, PREVIEW, PINNED, FOLDED, FOLDED_2, CHILD, FOLDED_CHILD]
);
same(['网页主楼', '网页回复', '网页置顶', '折叠评论', '第二页折叠评论', '楼中楼回复', '楼中楼折叠回复'],
    array_column($rows, 'content'), '评论正文');
same('2023-11-15 06:13:20', $rows[3]['date'], '折叠评论时间');
same([42, 42, 42, 42, 42, 42, 42], array_column($rows, 'id'), '同一个用户的多条评论均保留');
echo "PASS: web and App pagination, pinned comments, folded replies, gzip and deduplication\n";

$dynamic_subject = pb(1, OID) . pb(2, 11);
run_case([web_page(null)], [
    ['MainList', $dynamic_subject . pb(9, 2), frame(pb(1, pb(4, 1)) . pb(27, card($fold_page))), 0],
    ['FoldList', $dynamic_subject . pb(4, $fold_page), $fold_response, 0],
], [FOLDED], comment_type: 11);
echo "PASS: dynamic posts with an empty web list still receive folded comments\n";

run_case([web_page([web_row(ROOT, '主楼'), web_row(PREVIEW, '回复'), $pinned])], [
    ['MainList', $main, frame(pb(1, pb(4, 1)) . pb(27, card($fold_page))), 0],
    ['FoldList', $subject . pb(4, $fold_page), $fold_response, 0],
], [ROOT, PREVIEW, PINNED, FOLDED]);
echo "PASS: a web list of three comments still receives folded comments\n";

run_case([web_page([$pinned])], [
    ['MainList', $main, $main_response, 0],
    ['FoldList', $subject . pb(4, $fold_page), $fold_response, 0],
    ['MainList', $main . pb(10, pb(2, 'app-next')), '', 9],
], [PINNED, ROOT, PREVIEW, FOLDED], true);
echo "PASS: gRPC errors preserve the partial list and mark it incomplete\n";

run_case([web_page([$pinned])], [
    ['MainList', $main, $main_response, 0],
    ['FoldList', $subject . pb(4, $fold_page),
        frame(pb(1, reply(FOLDED, '折叠评论')) . pb(2, pb(1, 'main-fold'))), 0],
], [PINNED, ROOT, PREVIEW, FOLDED], true);
echo "PASS: repeated cursors stop pagination and preserve the partial list\n";

run_case([web_page([$pinned])], [
    ['MainList', $main, substr($main_response, 0, -1), 0],
], [PINNED], true);
echo "PASS: truncated gRPC frames preserve the web list\n";
