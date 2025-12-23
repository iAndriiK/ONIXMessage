<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 13:34:44
 */

namespace ONIXMessage;

use GuzzleHttp\Client;

class ONIXMessage {

    public $is_wrong_parameters = 0;
    public $items_count = 1;
    public $last_page = 0;
    public $last_processed = 0;
    public $last_modified = null;
    public $is_api_mode = false;

    private $model;
    private $dir;
    private $client;

    public $base_url = '';
    private $method = '';
    private static $api_url = 'https://ush.kyiv.ua:8443/';
    private static $request_url = '';
    private static $authorization_base64 = '';

    public function __construct($model) {
        try {
            $this->model = $model;
            $this->dir = dirname(__DIR__) . '/temp/';

            if ($this->model->request->get('output', 'string') == 'api') {
                $this->is_api_mode = true;
            }

            $token = $this->model->request->get('token', 'string');
            $feed_token = $this->model->settings->onix_token;
            if ($this->is_api_mode === false && !empty($feed_token) && 0 !== strcmp($token, $feed_token)) {
                throw new \Exception('Token not valid');
            }

            $this->base_url = $this->is_api_mode ? parse_url($model->config->base_url) : parse_url($model->config->root_url);
            if (empty($this->base_url)) {
                throw new \Exception('Host not found');
            }

            $this->base_url = $this->base_url['scheme'] . '://' . $this->base_url['host'];
            if ($this->is_api_mode === true) {
                $this->model->config->root_url = $this->base_url;
            }

            if (!class_exists('GuzzleHttp\Client')) {
                throw new \Exception('HTTP Libraries Not Found');
            }

            $enabled = $this->model->settings->onix_enabled;
            $login = $this->model->settings->onix_login;
            $password = $this->model->settings->onix_password;

            if ($this->is_api_mode === true
                && (
                    empty(self::$api_url) || empty($login) || empty($password)
                    || (empty($enabled) && empty($_SESSION['admin']))
                    || !($this->client = new Client())
                )
            ) {
                throw new \Exception('');
            }

            self::$authorization_base64 = base64_encode($login . ':' . $password);

            $this->last_modified = $this->model->settings->onix_last_update_date;
            if (empty($this->last_modified)) {
                $this->last_modified = null;
            } elseif ($this->is_api_mode === true
                && in_array($this->model->request->get('type', 'string'), ['catalog'])
                && (strtotime($this->last_modified) > strtotime('-1 minute') || !strcmp(date('Y-m-d'), date('Y-m-d', strtotime($this->last_modified))))
            ) {
                throw new \Exception('');
            }

            $this->last_page = (int)$this->model->settings->onix_last_page;
            $this->last_processed = (int)$this->model->settings->onix_last_product_on_page;

        } catch (\Exception $e) {
            $this->is_wrong_parameters = 1;
        }
    }

    public function __call($name, $arguments) {
        $data = empty($arguments) ? array() : array_shift($arguments);
        return $this->request($name, $data);
    }

    public function get_tmp_dir() {
        return $this->dir;
    }

    public function set_last_processed($num) {
        $this->last_processed += $num;
        $this->model->settings->onix_last_update_products = ($this->items_count * $this->last_page) + $this->last_processed;
        $this->model->settings->onix_last_product_on_page = $this->last_processed = empty($num) ? 0 : $this->last_processed;
    }

    public function set_last_page($num) {
        $this->model->settings->onix_last_product_on_page = $this->last_processed = 0;
        $this->model->settings->onix_last_page = $this->last_page = $num;
    }

    public function set_last_modified() {
        $this->model->settings->onix_last_update_date = date('Y-m-d H:i:s');
    }

    public function method($method) {
        $this->method = $method;
        $this->set_api_url();
        return $this;
    }

    public function is_card($name = '', $is_required = false) {
        if (empty($name) && $is_required === true) {
            return false;
        }

        $name = str_replace('*', '0', $name);
        $name = str_pad($name, 16, '0', STR_PAD_RIGHT);

        // Шаблоны номеров карт
        $cards = [
            'mono' => '(' . implode('|', [
                '((444111(?:770))(?:\d{7}))',
                '((444111(?:771))(?:\d{7}))',
                '((444111(?:772))(?:\d{7}))',
                '((444111(?:773))(?:\d{7}))',
                '((444111(?:774))(?:\d{7}))',
                '((444111)\d{3}(?:\d{7}))',
            ]) . ')',
            'privat' => '(' . implode('|', [
                '((516875(?:012))(?:\d{7}))',
                '((516875(?:020))(?:\d{7}))',
                '((516875(?:800))(?:\d{7}))',
                '((516875(?:801))(?:\d{7}))',
                '((516875(?:802))(?:\d{7}))',
                '((516875(?:803))(?:\d{7}))',
                '((516875(?:810))(?:\d{7}))',
                '((516875)\d{3}(?:\d{7}))',
            ]) . ')',
            'sens' => '(' . implode('|', [
                '((535557(?:332))(?:\d{7}))',
                '((535557)\d{3}(?:\d{7}))',
            ]) . ')',
            'accord' => '(' . implode('|', [
                '((516761(?:938))(?:\d{7}))',
                '((516761)\d{3}(?:\d{7}))',
            ]) . ')',
            'globus' => '(' . implode('|', [
                '((532343(?:1517))(?:\d{6}))',
                '((532343)\d{4}(?:\d{6}))',
            ]) . ')',
            'dnipro' => '(' . implode('|', [
                '((421113(?:0713))(?:\d{6}))',
                '((421113)\d{4}(?:\d{6}))',
            ]) . ')',
            'abank' => '(' . implode('|', [
                '((516915(?:002))(?:\d{7}))',
                '((516915)\d{3}(?:\d{7}))',
                '((432334(?:5024))(?:\d{6}))',
                '((432334)\d{4}(?:\d{6}))',
                '((440000(?:551))(?:\d{7}))',
                '((440000)\d{3}(?:\d{7}))',
            ]) . ')',
        ];

        // Если карта не соответствует, не добавляем в фид, пропускаем, идём дальше
        if (!preg_match('#^(?:' . implode('|', $cards) . ')#', str_replace(' ', '', $name))) {
            return false;
        }

        return true;
    }

    private function set_api_url() {
        self::$request_url = self::$api_url . implode('/', array_diff(explode('/', $this->method), array('')));
    }

    private function request($type = 'get', $params = array()) {
        if ($this->is_wrong_parameters) {
            return false;
        }

        try {
            $language = $this->model->languages->get_language($this->model->languages->lang_id());
            $response = $this->client->$type(self::$request_url, [
                'headers' => array(
                    'Authorization' => 'Basic ' . self::$authorization_base64,
                    'Accept-Language' => $language->iso2,
                    'Content-Type' => 'application/json',
                ),
                'query' => in_array($type, ['get']) && !empty($params) ? $params : null,
                'body' => !in_array($type, ['get']) && !empty($params) ? json_encode($params, JSON_UNESCAPED_UNICODE) : null,
                'verify' => false,
                'http_errors' => true,
                'timeout' => 25,
                'delay' => 1000,
                'on_stats' => function (\GuzzleHttp\TransferStats $stats) {
                    $this->model->log->set_log($stats->getRequest()->getMethod() . ' - ' . self::$request_url . ' - ' . json_encode(json_decode($stats->getRequest()->getBody()), JSON_UNESCAPED_UNICODE), 'onix', date('Y') . '/' . date('m'), date('Y-m-d'));
                }
            ]);
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            $this->model->settings->onix_last_error = array('date' => time(), 'message' => $e->getMessage());
            return false;
        } catch (\GuzzleHttp\Exception\BadResponseException $e) {
            $response = $e->getResponse();
        }

        $onix_last_error = $this->model->settings->onix_last_error;
        if (!empty($onix_last_error)) {
            $this->model->settings->onix_last_error = '';
        }

        $headers = $response->getHeaders();
        $response = $response->getBody();
        list($content_type) = explode(';', current($headers['Content-Type']));
        switch ($content_type) {
            case 'application/json':
                $response = $response->getContents();
                $response = json_decode($response, true);
                $this->model->settings->onix_last_error = $response;
                break;
        }

        if (!empty($response['success'])) {
            return true;
        }

        $_ENV['onix_error'] = $this->model->settings->onix_last_error = $response;

        $this->model->log->set_log($params, 'onix', date('Y') . '/' . date('m'), date('Y-m-d'));
        $this->model->log->set_log($response, 'onix', date('Y') . '/' . date('m'), date('Y-m-d'));

        return false;
    }

}