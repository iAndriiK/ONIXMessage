<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 13:03:11
 */

namespace ONIXMessage\Export\ExportFactory;

class ExportProductsFactory implements ExportFactoryInterface {

    protected $start_time;
    protected $integration;
    public $mode = 'added';

    public function __construct($integration, $start_time, $deleted = false) {
        $this->start_time = $start_time;
        $this->integration = $integration;

        $this->mode = $deleted === true ? 'deleted' : $this->mode;
    }

    public function create_export($model) {
        /* Фильтр по свойствам */
        $feature_id = array_filter((array)$model->settings->onix_export_products_features, function ($f) { return in_array($f, ['year', 'isbn']); }, ARRAY_FILTER_USE_KEY);
        $feature_id = empty($feature_id) ? 0 : reset($feature_id);

        /* Фильтр по меткам */
        $labels = (array)$model->settings->onix_export_products_labels;
        $label_id = empty($labels) ? array(0) : $labels;

        /* Фильтр по товару */
        $variant_id = $model->request->get('id', 'string');
        $variant_id_filter = empty($variant_id) || empty($_SESSION['admin']) ? $model->db->placehold('AND v.id in (SELECT variant_id FROM __variants_labels WHERE label_id in (?@))', $label_id) : $model->db->placehold('AND v.id = ?', (int)$variant_id);

        /* Фильтр по товару */
        $product_id = $model->request->get('product', 'string');
        $product_id_filter = empty($product_id) || empty($_SESSION['admin']) ? '' : $model->db->placehold('AND v.product_id = ?', (int)$product_id);

        $joins = [];
        $joins[] = 'LEFT JOIN __variants_onix_books vb ON vb.variant_id = v.id';
        $joins[] = 'LEFT JOIN __products p ON v.product_id = p.id';
        $joins = array_diff($joins, array(''));

        $where = [];
        $where[] = 'AND p.visible = 1';
        $where[] = 'AND v.price > 0';
        $where[] = $model->db->placehold('AND v.sku <> ?', '');
        $where[] = 'AND (vb.status IS NULL OR vb.status = 0)';
        // $where[] = 'AND v.feature_value_id > 0';
        $where[] = $model->db->placehold('AND v.product_id in (SELECT pf.product_id FROM __products_features_values pf LEFT JOIN __features_values fv ON fv.id = pf.value_id WHERE fv.feature_id = ?)', (int)$feature_id);
        $where[] = $variant_id_filter;
        $where[] = $product_id_filter;
        $where = array_diff($where, array(''));

        switch ($this->mode) {
            case 'added':
                return new \ONIXMessage\Export\ExportProducts($model, $this->integration, ['join' => $joins, 'where' => $where]);
        }
    }

}