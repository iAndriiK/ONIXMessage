<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 13:26:58
 */

if (!empty($_SERVER['HTTP_USER_AGENT']) && count(array_intersect_key($_GET, array_flip(['id', 'product', 'payment', 'label', 'start']))) > 0) {
    session_name(md5($_SERVER['HTTP_USER_AGENT']));
    session_start();
}

chdir(dirname(__DIR__, 2));
require_once(dirname(__DIR__, 2) . '/api/Home.php');
require_once(__DIR__ . '/vendor/autoload.php');
error_reporting(1);

if (!empty($argv)) {
    $_GET['output'] = 'api';
    for ($i = 1; $i < count($argv); $i++) {
        $arg = explode('=', $argv[$i]);
        $_GET[$arg[0]] = $arg[1];
    }
}

class Init {
    private $start_time;
    private $max_exec_time;

    public function __construct() {
        $this->start_time = microtime(true);
        $this->max_exec_time = min(30, ini_get('max_execution_time'));
        if (empty($this->max_exec_time)) {
            $this->max_exec_time = 30;
        }
    }

    public function fetch() {
        $model = new \Home();
        $integration = new \ONIXMessage\ONIXMessage($model);

        if ($integration->is_wrong_parameters) {
            return $integration->is_api_mode;
        }

        $xml = new \stdClass();
        $xml->currentPage = 0;
        $xml->pageCount = 1;

        while ($xml->currentPage < $xml->pageCount) {
            $exec_time = microtime(true) - $this->start_time;
            if ($exec_time + 1 >= $this->max_exec_time) {
                return true;
            }

            switch ($model->request->get('type')) {
                case 'onix':
                case 'catalog':
                    $export_factory = new \ONIXMessage\Export\ExportFactory\ExportProductsFactory($integration, $this->start_time);
                    break;
                case 'records':
                    $export_factory = new \ONIXMessage\Export\ExportFactory\ExportOrdersFactory($integration, $this->start_time);
                    break;
            }

            if (empty($export_factory) || !$export_factory instanceof \ONIXMessage\Export\ExportFactory\ExportFactoryInterface) {
                return false;
            }

            $export = $export_factory->create_export($model);
            if (false === ($xml = $export->export())) {
                return $integration->is_api_mode;
            }

            if ($integration->is_api_mode === true) {
                if (!empty($xml->variant_id)) {
                    $res = null;
                    while (true !== $res) {
                        $exec_time = microtime(true) - $this->start_time;
                        if ($exec_time + 1 >= $this->max_exec_time) {
                            return true;
                        }

                        $res = $integration->method('bom/action/message/onix/accept')->post(array(
                            'saveOriginal' => false,
                            'downloadImages' => false,
                            'ignoreInvalid' => false,
                            'testMode' => $model->settings->onix_enabled ? false : true,
                            'strOnixMessage' => base64_encode($xml->data),
                        ));

                        if (false === $res) {
                            foreach ($xml->variant_id as $variant_id) {
                                $model->variant_labels->delete_variant_labels($variant_id, (array)$xml->label_id);
                                $model->variants->update_variant($variant_id, array('onix' => array('mode' => 1)));
                            }
                        }
                    }

                    $ids = $xml->variant_id;
                    while (!empty($ids)) {
                        $variant_id = array_splice($ids, 0, ceil($integration->items_count / 3));
                        $model->variants->update_variant($variant_id, array('onix' => array('mode' => 2)));
                    }

                    $integration->set_last_processed(count($xml->variant_id));
                    $integration->set_last_page($xml->currentPage);
                    if (!($xml->currentPage < $xml->pageCount)) {
                        $integration->set_last_page(0);
                        $integration->set_last_modified();
                    }
                } else {
                    $integration->set_last_page(0);
                }
            } else {
                $xml->pageCount = $xml->currentPage;
                $response = new \ONIXMessage\Response\Response();
                $response->add_header("Content-type: text/xml; charset=UTF-8");
                $response->set_content("\xEF\xBB\xBF");
                $response->set_content($xml->data);
                $response->send();
            }
        }

        return true;
    }

}

$results = new Init();
if (!$results->fetch()) {
    header('HTTP/1.0 404 Not Found');
    $_GET['page_url'] = '404';
    $_GET['module'] = 'PageView';
    require_once('view/IndexView.php');
    print (new IndexView())->fetch();
}
exit();
