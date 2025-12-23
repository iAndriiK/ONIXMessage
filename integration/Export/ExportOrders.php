<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 23.12.2025
 * Time: 11:26:58
 */

namespace ONIXMessage\Export;

class ExportOrders extends Export {

    private static $filter = [];

    public function __construct($model, $integration, $filter = []) {
        parent::__construct($model, $integration);
        self::$filter = $filter;
    }

    public function export() {
        $result = new \stdClass();
        $result->currentPage = 1 + (int)$this->integration->last_onix_page;
        $result->pageCount += $result->currentPage === $result->pageCount ? 1 : 0;
        $result->itemsCount = $this->integration->is_api_mode ? $this->integration->items_count : PHP_INT_MAX;

        $join = empty(self::$filter['join']) ? '' : implode("\n", self::$filter['join']);
        $where = empty(self::$filter['where']) ? '' : implode("\n", self::$filter['where']);
        $feature_id = empty(self::$filter['feature_id']) ? 0 : self::$filter['feature_id'];

        $this->model->db->query("SELECT
            p.id as purchase_id,
            p.product_id,
            p.amount,
            ROUND(p.price, 2) as price,
            o.paid,
            o.date,
            o.payment_method_id,
            o.payment_date,
            o.payment_details,
            pm.settings as payment_settings,
            IFNULL(NULLIF(p.sku, ''), v.sku) as sku
        FROM __purchases p
        LEFT JOIN __orders o ON o.id = p.order_id
        LEFT JOIN __payment_methods pm ON pm.id = o.payment_method_id
        LEFT JOIN __variants v ON v.id = p.variant_id
        $join
        WHERE 1
            $where
        ORDER BY o.id DESC LIMIT ?, ?", ($result->currentPage - 1) * $result->itemsCount, $result->itemsCount);
        $products = array_map(function ($p) {
            $payment_details = empty($p->payment_details) ? array() : json_decode(base64_decode($p->payment_details), true);

            // Получаем номер карты
            $payment_cards = array_filter($payment_details, function ($pd) { return preg_match('/^sender_card.+$/ui', $pd); }, ARRAY_FILTER_USE_KEY);
            $payment_cards = array_intersect_key($payment_cards, array_flip(['sender_card9x1', 'sender_card_mask2']));
            $payment_cards = array_map(function ($pc) {
                $pc = preg_replace('~[^\d\*]~', '', $pc);
                $pc = preg_replace('/\*{1,}/', '*_*', $pc);
                $pc = explode('*', $pc);
                for ($i = 0; $i < count($pc); $i++) {
                    $value = $pc[$i];
                    switch ($value) {
                        case '_':
                            $pc[$i] = str_pad('', 16 - (strlen(implode('', $pc)) - 1), '*');
                            break;
                    }
                }
                $pc = implode('', $pc);
                return $pc;
            }, $payment_cards);
            $p->payment_details = $payment_details;
            $p->payment_card = empty($payment_cards) ? '' : reset($payment_cards);

            return $p;
        }, $this->model->db->results());

        if ($this->model->request->get('debug', 'boolean') === false) {
            $products = array_filter($products, function ($p) {
                preg_match('#^([\d]+)(?:.+)#', $p->payment_card, $matches);
                $mask = empty($matches) ? '' : end($matches);

                // Если карта не соответствует, не добавляем в фид, пропускаем, идём дальше
                return $this->integration->is_card($mask, true);
            });
        }

        $xml = new \SimpleXMLElement("<?xml version=\"1.0\" encoding=\"UTF-8\"?><RecordList></RecordList>");

        if (!empty($products)) {
            $p_ids = array();
            foreach ($products as $p) {
                if (!in_array($p->product_id, $p_ids)) {
                    $p_ids[] = $p->product_id;
                }
            }

            if (!empty($p_ids)) {
                $features_values = array();
                foreach ($this->model->features_values->get_features_values(array('product_id' => $p_ids, 'feature_id' => $feature_id)) as $fv) {
                    $features_values[$fv->id] = $fv;
                }

                $products_values = array();
                foreach ($this->model->features_values->get_product_value_id($p_ids) as $pv) {
                    $products_values[$pv->product_id][] = $pv->value_id;
                }
            }

            $report = $xml->addChild ( "EBookReport" );
            $report->addChild ( "DateTime", date('Y-m-d H:i:s.000O') );

            $sender = (array)$this->model->settings->onix_sender;
            $report->addChild ( "Supplier", htmlspecialchars($sender['id']) );

            $from_date = empty($from_date) ? strtotime(substr(reset($products)->date, 0, 10)) : strtotime('-1 month', strtotime(date('Y-m-01', strtotime($from_date))));
            $report->addChild ( "Year", date('Y', $from_date) );
            $report->addChild ( "Month", date('m', $from_date) );
            $report->addChild ( "Comment", "" );

            $payment_settings = (array)$this->model->settings->onix_payment_methods;

            foreach ($products as $p) {
                $product_values = array();
                if (!empty($products_values[$p->product_id])) {
                    $product_values = array_intersect_key($features_values, array_flip($products_values[$p->product_id]));
                }

                // Получим свойство ISBN
                $values = $this->get_feature_values($product_values, 'isbn');
                $isbn = empty($values) ? '' : preg_replace('~[^\d]~', '', reset($values)->value);

                // Получим свойство Рік
                $values = $this->get_feature_values($product_values, 'year');
                $year = empty($values) ? '0000' : reset($values)->value;

                $p->payment_settings = array_fill_keys(['mcc', 'mid', 'tid'], '');
                $ps = array_filter($payment_settings, function ($ps) use ($p) { return $p->payment_method_id == $ps->id; });
                if (!empty($ps)) {
                    $ps = reset($ps);
                    $p->payment_settings = array_replace($p->payment_settings, array_intersect_key((array)$ps, $p->payment_settings));
                }

                list($timestamp, $ms) = explode('.', $p->payment_details['end_date'] / 1000);
                $date = new \DateTime();
                $date->setTimestamp($timestamp);
                $payment_date = $date->format('Y-m-d H:i:s') . '.' . sprintf('%03d', $ms) . $date->format('O');

                $r1 = $report->addChild ( "EBookReportItem" );
                $r1_1 = $r1->addChild ( "DateTime", $payment_date );
                $r1_1 = $r1->addChild ( "AID", empty($p->payment_details['acq_id']) ? '' : htmlspecialchars($p->payment_details['acq_id']) );
                $r1_1 = $r1->addChild ( "MID", empty($p->payment_settings['mid']) ? '' : htmlspecialchars($p->payment_settings['mid']) );
                $r1_1 = $r1->addChild ( "MCC", empty($p->payment_settings['mcc']) ? '' : htmlspecialchars($p->payment_settings['mcc']) );
                $r1_1 = $r1->addChild ( "TID", empty($p->payment_settings['tid']) ? '' : htmlspecialchars($p->payment_settings['tid']) );
                $ps = empty($p->payment_details['sender_card_type']) ? '' : htmlspecialchars(strtoupper($p->payment_details['sender_card_type']));
                switch ($ps) {
                    case 'MC':
                        $ps = 'MasterCard';
                        break;
                    case 'VISA':
                        $ps = 'Visa';
                        break;
                }
                $r1_1 = $r1->addChild ( "PS", htmlspecialchars($ps) );
                $r1_1 = $r1->addChild ( "BIN", htmlspecialchars($p->payment_card) );
                if ($this->model->request->get('debug', 'boolean') === true) {
                    $r1_1->addAttribute( 'Valid', $this->integration->is_card($p->payment_card, true) ? 'true' : 'false' );
                }
                $r1_1 = $r1->addChild ( "Type", count(array_intersect_key($p->payment_details, array_flip(['rrn_debit']))) === 0 ? 'r' : 'p' );
                $r1_1 = $r1->addChild ( "Transaction", htmlspecialchars(current(array_intersect_key($p->payment_details, array_flip(['rrn_debit', 'rrn_credit'])))) );
                $r1_1 = $r1->addChild ( "Operation", "expenses" );
                $r1_1 = $r1->addChild ( "Product", "ua.ubi.prd." . $sender['id'] . "." . $isbn . ".B." . $year . "." . "1" );
                $r1_1 = $r1->addChild ( "Qty", $p->amount );
                $r1_1 = $r1->addChild ( "Sum", number_format($p->price, 1, '.', '') );
            }
        }

        return (object)[
            'purchase_id' => array_map(function ($p) { return $p->purchase_id; }, $products),
            'data' => preg_replace("/\n|\r/u", '', $xml->asXML()),
        ];
    }

}