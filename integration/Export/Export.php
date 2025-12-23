<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 12:56:29
 */

namespace ONIXMessage\Export;

abstract class Export {

    protected $model;
    protected $language;
    protected $languages;
    protected $integration;
    protected $main_url;
    protected $sender;
    protected $sender_address;
    protected $product_forms;
    protected $product_classifications;
    protected $audience;
    protected $currencies;
    protected $features;
    protected $main_currency;
    protected $main_brand;

    public function __construct($model, $integration) {
        $this->model = $model;
        $this->integration = $integration;

        $this->languages = array_map(function ($language) {
            $language->iso2 = match ($language->href_lang) {
                'uk' => 'ukr',
                'en' => 'eng',
                default => $language->href_lang
            };
            return $language;
        }, $this->model->languages->get_languages());
        $this->language = $this->languages[$this->model->languages->lang_id()];
        $this->languages = array_filter($this->languages, function ($l) { return $l->id != $this->language->id; });

        $this->main_url = $this->integration->base_url . '/' . (empty($this->language) ? '' : $this->model->languages->get_lang_link());

        // Sender
        $this->sender = (array)$this->model->settings->onix_sender;

        // Sender Address
        $this->sender_address = (array)$this->model->settings->onix_address;

        // ProductForm
        $this->product_forms = (array)$this->model->settings->onix_product_form;

        // ProductClassificationCode
        $this->product_classifications = (array)$this->model->settings->onix_product_classification;

        // Audience
        $this->audience = (array)$this->model->settings->onix_audience;

        // Валюты
        $this->currencies = $this->model->money->get_currencies(array('enabled' => 1));
        $this->main_currency = reset($this->currencies);

        // Основной бренд
        $this->main_brand = current($this->model->brands->get_brands(array('limit' => 1)));
        if ($this->main_brand && !empty($this->languages)) {
            $this->main_brand->languages = array_fill_keys(array_keys($this->languages), null);
            $fields = implode(',', array_intersect($this->model->languages->get_fields('brands'), array('name')));
            $this->model->db->query("SELECT lang_id, brand_id, $fields FROM __lang_brands WHERE lang_id in (?@) AND brand_id = ?", array_keys($this->languages), $this->main_brand->id);
            foreach ($this->model->db->results() as $result) {
                $this->main_brand->languages[$result->lang_id] = (object)array_intersect_key((array)$result, array_flip(explode(',', $fields)));
            }
        }
    }

    protected function get_feature_values($product_values, $setting_id) {
        $features = array_diff((array)$this->model->settings->onix_export_products_features, array(null));
        $feature = array_filter($features, function ($s_id) use ($setting_id) { return 0 === strcmp($s_id, $setting_id); }, ARRAY_FILTER_USE_KEY);
        $feature_id = empty($feature) ? null : reset($feature);
        $values = empty($feature_id) ? array() : array_filter($product_values, function ($pv) use ($feature_id) { return $pv->feature_id == $feature_id; });
        return $values;
    }

    abstract public function export();

}
