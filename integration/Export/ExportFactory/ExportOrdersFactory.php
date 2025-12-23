<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 23.12.2025
 * Time: 11:28:49
 */

namespace ONIXMessage\Export\ExportFactory;

class ExportOrdersFactory implements ExportFactoryInterface {

    protected $start_time;
    protected $integration;

    public function __construct($integration, $start_time) {
        $this->start_time = $start_time;
        $this->integration = $integration;
        $_GET = empty($_SESSION['admin']) ? array_intersect_key($_GET, array_flip(['type'])) : $_GET;
    }

    public function create_export($model) {
        /* Фильтр по свойствам */
        $feature_id = array_filter((array)$model->settings->onix_export_products_features, function ($f) { return in_array($f, ['year', 'isbn']); }, ARRAY_FILTER_USE_KEY);
        $feature_id = empty($feature_id) ? [0] : $feature_id;

        /* Фильтр по меткам */
        $labels = (array)$model->settings->onix_export_products_labels;
        $label_id = empty($labels) ? array(0) : $labels;

        $joins = [];

        $where = [];
        $where[] = 'AND o.paid = 1';
        $where[] = 'AND o.payment_date IS NOT NULL';
        $where[] = 'AND o.payment_details IS NOT NULL';
        $where[] = $model->db->placehold('AND p.product_id in (SELECT pf.product_id FROM __products_features_values pf LEFT JOIN __features_values fv ON fv.id = pf.value_id WHERE fv.feature_id in (?@))', (array)$feature_id);
        $where[] = $model->db->placehold('AND p.variant_id in (SELECT vl.variant_id FROM __variants_labels vl WHERE vl.label_id in (?@))', $label_id);
        $where[] = 'AND TRUNCATE(p.price, 1) > 0';

        /* Фильтр по дате */
        $from_date = $model->request->get('start', 'string');
        $from_date = empty($from_date) || empty($_SESSION['admin']) ? date('Y-m-d') : date('Y-m-d', strtotime('+1 month', strtotime($from_date)));

        /* Фильтр по номеру заказа */
        $order_id = $model->request->get('id', 'integer');
        if (!empty($order_id)) {
            $where[] = $model->db->placehold('AND p.order_id = ?', $order_id);
        } else {
            $model->db->query('SET @CURDATE = DATE(?)', $from_date);
            $where[] = 'AND o.date BETWEEN SUBDATE(SUBDATE(@CURDATE, DAY(@CURDATE) - 1), INTERVAL 1 MONTH) AND SUBDATE(@CURDATE, DAY(@CURDATE) - 1)';
        }

        // /* Фильтр по метке заказа */
        // $label = $model->request->get('label', 'integer');
        // if (!empty($label)) {
        //     $where[] = $model->db->placehold('AND p.order_id in (SELECT ol.order_id FROM __orders_labels ol WHERE ol.label_id in (?@))', (array)$label);
        // }

        /* Фильтр по способу оплаты заказа */
        $payment = $model->request->get('payment', 'integer');
        if (!empty($payment)) {
            $where[] = $model->db->placehold('AND o.payment_method_id in (?@)', (array)$payment);
        }

        // /* Фильтр по метке заказа, если ничего не выбрано */
        // if (empty($payment) && empty($label) && empty($order_id)) {
        //     $where[] = $model->db->placehold('AND p.order_id in (SELECT ol.order_id FROM __orders_labels ol WHERE ol.label_id in (?@))', (array)$label_id);
        // }

        return new \ONIXMessage\Export\ExportOrders($model, $this->integration, ['join' => $joins, 'where' => $where, 'feature_id' => $feature_id]);
    }

}