<?php

namespace bilibili_dynamic_lottery;

use Exception;

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'autoload.php';

class Comment_List_Service extends Base_Service
{


    /**
     * 评论区ID
     *
     * @var int|null
     */
    private $comment_area_id;

    /**
     * 评论类型ID
     *
     * @var int|null
     */
    private $comment_type;

    /**
     * 评论总数
     * @var int
     */
    private $comment_count = 0;
    private bool $app_comments_incomplete = false;
    private ?Bilibili_App_Replies $app_replies;

    public function __construct($id_request = null, ?Bilibili_App_Replies $app_replies = null)
    {
        parent::__construct($id_request);
        $this->app_replies = $app_replies;
    }

    /**
     * 获取评论列表里的用户
     * 
     * @param string $id
     * @return resource 包含请求结果的临时文件路径
     */
    public function get_comment_list($id)
    {
        //关闭session写入, 避免锁会话
        Session_Cache::close_write();
        $this->app_comments_incomplete = false;

        //设置 评论区ID 和 评论类型
        $this->set_comment_area_id_and_comment_type_id($id);

        $query_data = [
            'type' => $this->comment_type,
            'oid' => $this->comment_area_id,
            'mode' => 2, //只按时间排序,
            'ps' => 30,
        ];


        $continue_while_flag = true;
        //统计结果进度
        $result_count = 0;
        $seen = [];
        // 创建一个临时文件用来储存结果
        $temp_result_file = tmpfile();
        if ($temp_result_file === false)
        {
            throw new Exception('无法创建评论结果文件');
        }

        do
        {
            sleep(1);

            $query_data = Bilibili_Wbi_Token::add_wbi_token($query_data);

            $url = Bilibili_Api::GET_COMMENT_LIST;

            try
            {

                //使用代理API域名来访问, 降低被风控拦截的几率
                $url = Bilibili_Api::use_custom_proxy_api_bilibili_domain($url);

                $response = Curl_Manager::get_json($url, $query_data);
                $this->check_is_triggered_bilibili_firewall($response);
                $response_data = $response['data'] ?? null;

                $cursor = $response_data['cursor'] ?? null;
                throw_exception_if_is_null($cursor, '无法获取 cursor 数据');
                //提取评论列表
                $array_reply = $response_data['replies'] ?? [];
                //如果评论列表不存在
                if (!is_array($array_reply))
                {
                    $url .= '?' . http_build_query($query_data);
                    //抛出错误 来增加错误计数
                    throw new Exception('无法获取评论列表: ' . $url . ' => ' . json_encode($response));
                }

                // 网页仅返回三条时也继续补抓，因为其余评论可能已被折叠。
                $pinned = $response_data['top_replies'] ?? [];
                $batch = is_array($pinned) ? array_merge($array_reply, $pinned) : $array_reply;
                $this->write_comment_batch($temp_result_file, $batch, $seen, $result_count);

                //如果还有下一页
                if ($cursor['is_end'] === false)
                {

                    $offset = $cursor['pagination_reply']['next_offset'] ?? null;
                    throw_exception_if_is_null($offset, '无法获取 下一页的 pagination_str 数据');

                    //更新请求参数
                    $query_data['pagination_str'] = json_encode([
                        'offset' => $offset,
                    ]);
                }
                else
                {
                    //更改 结束flag, 退出循环
                    $continue_while_flag = false;
                }
            }
            //如果是自定义错误 直接抛出
            catch (Curl_response_exception $e)
            {
                throw $e;
            }
            //如果出现普通错误
            catch (Exception $e)
            {
                //记录错误信息
                error_log($url . ' : ' . $e->getMessage());

                //检测是否触发了B站服务器风控
                $this->check_is_triggered_bilibili_firewall($e->getMessage());
                //记录错误次数, 如果错误次数达到了上限, 抛出错误
                $this->add_error_time_and_check_max_error_time();
            }

            //休息1秒后再请求
            sleep(1);
        }
        //持续循环直到有自定义错误抛出或者 触发结束循环的flag
        while ($continue_while_flag);

        try
        {
            $app_replies = $this->app_replies ?? new Bilibili_App_Replies();
            foreach ($app_replies->get_batches((int) $this->comment_area_id, (int) $this->comment_type) as $batch)
            {
                $this->write_comment_batch($temp_result_file, $batch, $seen, $result_count);
            }
        }
        catch (Exception $error)
        {
            $this->app_comments_incomplete = true;
            error_log($error->getMessage());
        }

        write_end_array_to_file($temp_result_file);

        return $temp_result_file;
    }

    public function app_comments_incomplete(): bool
    {
        return $this->app_comments_incomplete;
    }

    private function write_comment_batch($file, array $replies, array &$seen, int &$count): void
    {
        $models = [];
        self::append_comment_models($replies, $seen, $models);
        if ($models !== [])
        {
            write_array_to_file($file, array_values($models), $count === 0);
            // 一整批转换完成后再登记 ID，避免页面重试时丢失只转换未写入的评论。
            $seen += array_fill_keys(array_keys($models), true);
            $count += count($models);
        }
        $this->update_request_progress($count, $this->comment_count);
    }

    private static function append_comment_models(array $replies, array $seen, array &$models): void
    {
        foreach ($replies as $reply)
        {
            if (!is_array($reply))
            {
                continue;
            }
            $id = $reply['rpid_str'] ?? $reply['rpid'] ?? null;
            $children = $reply['replies'] ?? [];
            if ($id && !isset($seen[$id]) && !isset($models[$id]))
            {
                unset($reply['replies']);
                $reply['rpid'] = $reply['rpid'] ?? $id;
                $models[$id] = User_Model::create_by_comment($reply);
            }
            if (is_array($children))
            {
                self::append_comment_models($children, $seen, $models);
            }
        }
    }

    /**
     * 设置 评论区ID 和 评论类型
     *
     * @param string $id
     * @return void
     * @throws Exception
     */
    private function set_comment_area_id_and_comment_type_id($id)
    {
        //获取详情数据
        $detail_model = $this->get_detail($id);

        //从动态详情中提取 评论区ID 和 评论类型 和 评论总数
        $this->comment_area_id = $detail_model->comment_area_id;
        $this->comment_type = $detail_model->comment_type;
        $this->comment_count = $detail_model->comment_count;
    }
}

// $x = new Comment_List_Service();
// $result = $x->get_comment_list('942831233970208823');
// echo json_encode($result);
