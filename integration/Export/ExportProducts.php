<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 12:51:10
 */

namespace ONIXMessage\Export;

class ExportProducts extends Export {

    private static $filter = [];

    public function __construct($model, $integration, $filter = []) {
        parent::__construct($model, $integration);
        self::$filter = $filter;
    }

    public function export() {
        $px = ($this->language ? 'lp' : 'p');
        $vx = ($this->language ? 'lv' : 'v');
        $bx = ($this->language ? 'lb' : 'b');

        $result = new \stdClass();
        $result->currentPage = $this->integration->is_api_mode === true && !$this->model->request->get('id', 'integer') ? 1 + (int)$this->integration->last_page : 1;
        $result->itemsCount = $this->integration->is_api_mode === true ? $this->integration->items_count : $this->model->request->get('limit', 'integer', PHP_INT_MAX);
        $result->pageCount = 0;

        $join = empty(self::$filter['join']) ? '' : implode("\n", self::$filter['join']);
        $where = empty(self::$filter['where']) ? '' : implode("\n", self::$filter['where']);

        $this->model->db->query("SELECT count(DISTINCT v.id) as count
            FROM __variants v
            $join
            WHERE 1 $where");
        $result->productsCount = $this->model->db->result('count');
        $result->pageCount = ceil($result->productsCount / $result->itemsCount);

        $this->model->db->query("SELECT
                $px.description,
                b.id as brand_id,
                $bx.name as brand_name,
                v.price,
                v.weight,
                NULLIF(v.compare_price, 0.00) as compare_price,
                v.currency_id,
                IFNULL(v.stock, ?) as stock,
                v.sku,
                v.id as variant_id,
                $px.name as product_name,
                $vx.name as variant_name,
                p.id as product_id,
                p.url,
                p.created as start_date,
                $px.annotation,
                p.main_category_id as category_id,
                v.feature_value_id as value_id,
                c.rate_from,
                c.rate_to,
                IFNULL(vb.mode, 1) as mode
            FROM __variants v
            $join
            LEFT JOIN __lang_variants lv ON lv.variant_id = v.id AND lv.lang_id = ?
            LEFT JOIN __lang_products lp ON lp.product_id = p.id AND lp.lang_id = ?
            LEFT JOIN __brands b ON p.brand_id = b.id
            LEFT JOIN __lang_brands lb ON lb.brand_id = b.id AND lb.lang_id = ?
            LEFT JOIN __currencies c ON c.id = v.currency_id
            WHERE 1 $where
            GROUP BY v.id
            ORDER BY v.product_id, v.position LIMIT ?, ?", $this->model->settings->max_order_amount, $this->language->id, $this->language->id, $this->language->id, ($result->currentPage - 1) * $result->itemsCount, $result->itemsCount);
        $products = $this->model->db->results();
        if (!empty($products)) {
            $p_ids = array_map(function ($p) { return $p->product_id; }, $products);
            $p_ids = array_unique($p_ids);

            $p_languages = array();
            if (!empty($this->languages)) {
                $fields = implode(',', array_intersect($this->model->languages->get_fields('products'), array('name', 'annotation', 'description')));
                $this->model->db->query("SELECT lang_id, product_id, $fields FROM __lang_products WHERE lang_id in (?@) AND product_id in (?@)", array_keys($this->languages), $p_ids);
                foreach ($this->model->db->results() as $lang) {
                    $p_languages[$lang->product_id][$lang->lang_id] = (object)array_diff_key((array)$lang, array_flip(['lang_id', 'product_id']));
                }
            }

            $v_languages = array();
            if (!empty($this->languages)) {
                $fields = implode(',', array_map(function ($l) { return 'l.' . $l; }, array_intersect($this->model->languages->get_fields('variants'), array('name'))));
                $this->model->db->query("SELECT l.lang_id, l.variant_id, $fields FROM __lang_variants l LEFT JOIN __variants v ON v.id = l.variant_id WHERE l.lang_id in (?@) AND v.product_id in (?@)", array_keys($this->languages), $p_ids);
                foreach ($this->model->db->results() as $lang) {
                    $v_languages[$lang->variant_id][$lang->lang_id] = (object)array_diff_key((array)$lang, array_flip(['lang_id', 'variant_id']));
                }
            }

            $p_images = array();
            foreach ($this->model->products->get_images(array('product_id' => $p_ids)) as $image) {
                $p_images[$image->product_id][] = $image->filename;
            }

            $brands = array();
            foreach ($this->model->brands->get_brands(array('product_id' => $p_ids, 'limit' => 0)) as $brand) {
                $brands[$brand->id] = $brand;
                $brands[$brand->id]->languages = array_fill_keys(array_keys($this->languages), null);
            }

            if (!empty($brands) && !empty($this->languages)) {
                $fields = implode(',', array_intersect($this->model->languages->get_fields('brands'), array('name')));
                $this->model->db->query("SELECT lang_id, brand_id, $fields FROM __lang_brands WHERE lang_id in (?@) AND brand_id in (?@)", array_keys($this->languages), array_keys($brands));
                foreach ($this->model->db->results() as $lang) {
                    $brands[$lang->brand_id]->languages[$lang->lang_id] = (object)array_intersect_key((array)$lang, array_flip(explode(',', $fields)));
                }
            }

            $features_values = array();
            foreach ($this->model->features_values->get_features_values(array('product_id' => $p_ids)) as $fv) {
                $features_values[$fv->id] = $fv;
                $features_values[$fv->id]->languages = array_fill_keys(array_keys($this->languages), null);
            }

            if (!empty($features_values) && !empty($this->languages)) {
                $fields = implode(',', array_intersect($this->model->languages->get_fields('features_values'), array('value')));
                $this->model->db->query("SELECT lang_id, feature_value_id, $fields FROM __lang_features_values WHERE lang_id in (?@)", array_keys($this->languages));
                foreach ($this->model->db->results() as $lang) {
                    $features_values[$lang->feature_value_id]->languages[$lang->lang_id] = (object)array_intersect_key((array)$lang, array_flip(explode(',', $fields)));
                }
            }

            $products_values = array();
            foreach ($this->model->features_values->get_product_value_id($p_ids) as $pv) {
                $products_values[$pv->product_id][] = $pv->value_id;
            }
        }

        $no_spaces = "<?xml version=\"1.0\" encoding=\"UTF-8\"?><ONIXMessage release=\"3.0\" xmlns=\"http://ns.editeur.org/onix/3.0/reference\"></ONIXMessage>";
        $xml = new \SimpleXMLElement($no_spaces);

        $header = $xml->addChild ( "Header" );

        if (isset($this->sender)) {
            $s = $header->addChild ( "Sender" );
            $si = $s->addChild ( "SenderIdentifier" );
            $si->addChild ( "SenderIDType", htmlspecialchars($this->sender['type_id']) );
            $si->addChild ( "IDValue", htmlspecialchars($this->sender['id']) );
            $s->addChild ( "SenderName", htmlspecialchars($this->sender['name']) );
            $s->addChild ( "ContactName", htmlspecialchars($this->sender['contact_name']) );
            $s->addChild ( "TelephoneNumber", htmlspecialchars($this->sender['phone']) );
            $s->addChild ( "EmailAddress", htmlspecialchars($this->sender['email']) );
        }

        if (isset($this->sender_address)) {
            $s = $header->addChild ( "Addressee" );
            $si = $s->addChild ( "AddresseeIdentifier" );
            $si->addChild ( "AddresseeIDType", htmlspecialchars($this->sender_address['type_id']) );
            $si->addChild ( "IDValue", htmlspecialchars($this->sender_address['id']) );
            $s->addChild ( "AddresseeName", htmlspecialchars($this->sender_address['name']) );
            $s->addChild ( "ContactName", htmlspecialchars($this->sender_address['contact_name']) );
            $s->addChild ( "TelephoneNumber", htmlspecialchars($this->sender_address['phone']) );
            $s->addChild ( "EmailAddress", htmlspecialchars($this->sender_address['email']) );
        }

        $header->addChild ( "MessageNumber", "1" );
        $header->addChild ( "SentDateTime", date('Ymd Hi') );

        $messages = array('uk' => 'Перша партія описів продуктів', 'en' => 'The first part of products descriptions');
        $m = $header->addChild ( "MessageNote", isset($messages[$this->language->label]) ? htmlspecialchars($messages[$this->language->label]) : "" );
        $m->addAttribute( "language", $this->language->iso2 );
        foreach ($this->languages as $l) {
            $m = $header->addChild ( "MessageNote", isset($messages[$l->label]) ? htmlspecialchars($messages[$l->label]) : "" );
            $m->addAttribute( "language", $l->iso2 );
        }

        $header->addChild ( "DefaultLanguageOfText", htmlspecialchars($this->language->iso2) );
        $header->addChild ( "DefaultPriceType", "02" );
        $header->addChild ( "DefaultCurrencyCode", htmlspecialchars($this->main_currency->code) );

        $prev_product_id = null;

        foreach ($products as $p) {
            $variant_url = '';
            if ($prev_product_id === $p->product_id) {
                $variant_url = '?' . http_build_query(['variant' => $p->variant_id]);
            }
            $prev_product_id = $p->product_id;

            $product_values = array();
            if (!empty($products_values[$p->product_id])) {
                $product_values = array_intersect_key($features_values, array_flip($products_values[$p->product_id]));
            }

            // Получим свойство ISBN
            $values = $this->get_feature_values($product_values, 'isbn');
            $p->isbn = empty($values) ? '' : preg_replace('~[^\d]~', '', reset($values)->value);

            // Получим свойство Рік
            $values = $this->get_feature_values($product_values, 'year');
            $year = empty($values) ? '0000' : reset($values)->value;

            // Получим бренд - Видавництво
            $brand = empty($brands[$p->brand_id]) ? null : $brands[$p->brand_id];

            $item = $xml->addChild ( "Product" );
            $item->addChild ( "RecordReference", "ua.ubi.prd."  . $this->sender['id'] . "." . $p->isbn . ".B." . $year . "." . "1" );
            $item->addChild ( "NotificationType", str_pad((int)$p->mode + 2, 2, '0', STR_PAD_LEFT) ); // @ToDo <!-- 03 - перше внесення, 04 - модифікація, 05 - знищення -->

            if (isset($this->main_brand) && isset($brand)) {
                $item->addChild ( "RecordSourceType", 0 !== strcmp($this->main_brand->id, $brand->id) ? "11" : "01" );
            } else {
                $item->addChild ( "RecordSourceType", "00" );
            }

            $p1 = $item->addChild ( "RecordSourceIdentifier" );
            $p1->addChild ( "RecordSourceIDType", "01" );
            $p1->addChild ( "IDTypeName", "ua.ubi" );
            $p1->addChild ( "IDValue", htmlspecialchars($this->sender['id']) );

            $p1 = $item->addChild ( "ProductIdentifier" );
            $p1->addChild ( "ProductIDType", "15" );
            $p1->addChild ( "IDValue", htmlspecialchars($p->isbn) );

            $p1 = $item->addChild ( "ProductIdentifier" );
            $p1->addChild ( "ProductIDType", "01" );
            $p1->addChild ( "IDValue", htmlspecialchars($p->sku) );

            $p1 = $item->addChild ( "DescriptiveDetail" );
            $p1->addChild ( "ProductComposition", "00" );

            $values = $this->get_feature_values($product_values, 'binding');
            $binding = empty($values) ? '' : reset($values);

            $product_form = array_filter($this->product_forms, function ($pf) use ($binding) { return $pf->value_id == $binding->id; });
            $product_form = empty($product_form) ? $this->product_forms : $product_form;
            if (!empty($product_form)) {
                /* <!-- AC - аудіо компакт-диск, AI - DVD аудіо, BA - книга, BB - книга в твердій палітурці,  -->
                 * <!-- BC - книга в мʼякій палітурці, BG - в шкіряній палітурці,  -->
                 */
                $p1->addChild ( "ProductForm", reset($product_form)->value );
                /* <!-- B305 - проклеєна, B310 - прошита, дуже варіативний List 175: Product form detail --> */
                $p1->addChild ( "ProductFormDetail", reset($product_form)->value_detail );
            }
            $p1->addChild ( "ProductContentType", "1" ); // @ToDo <!-- кіл книг у пачці, ця інфа є тільки в 1с -->

            $values = $this->get_feature_values($product_values, 'measure');
            $measure = empty($values) ? '' : reset($values)->value;
            if (!empty($measure)) {
                preg_match('/^(\d+)\s?\S\s?(\d+)(?:\s?\S\s?(\d+))?$/ui', $measure, $matches);
                array_shift($matches);
                $measures = array_fill_keys(['height', 'width', 'length'], 0);
                foreach (array_keys($measures) as $i => $k) {
                    if (isset($matches[$i])) {
                        $measures[$k] = $matches[$i];
                    }
                }
                // $measures = array_reverse($measures);
                $measures = array_values($measures);
                foreach ($measures as $i => $value) {
                    $p1_1 = $p1->addChild ( "Measure" );
                    /* <!-- 01-довжина в mm --> <!--02-ширина в mm --> <!-- 03-товщина в mm --> */
                    $p1_1->addChild ( "MeasureType", str_pad($i + 1, 2, '0', STR_PAD_LEFT) );
                    $p1_1->addChild ( "Measurement", $value );
                }
            }

            $p1_1 = $p1->addChild ( "Measure" );
            $p1_1->addChild ( "MeasureType", "08" ); /* <!-- 08-вага в gr --> */
            $p1_1->addChild ( "Measurement", (float)$p->weight * 1000 );

            $p1->addChild ( "CountryOfManufacture", "UA" );

            $p1_1 = $p1->addChild ( "ProductClassification" );
            $p1_2 = $p1_1->addChild ( "ProductClassificationType", "07" );
            $p1_2 = $p1_1->addChild ( "ProductClassificationTypeName", "ua.ubi.LitType" );

            $product_classification = array();
            if (!empty($p->category_id)) {
                $category = $this->model->categories->get_category(intval($p->category_id));
                if ($category && $category->path) {
                    $categories = array_reverse($category->path);
                    while (empty($product_classification) && !empty($categories)) {
                        $category = array_shift($categories);
                        $product_classification = array_filter($this->product_classifications, function ($pc) use ($category) { return $pc->category_id == $category->id; });
                    }
                }
                $product_classification = empty($product_classification) ? [ (object)['code' => 'fiction'] ] : $product_classification;
                if (!empty($product_classification)) {
                    $p1_2 = $p1_1->addChild ( "ProductClassificationCode", reset($product_classification)->code );
                }
            }

            $p1_1 = $p1->addChild ( "TitleDetail" );
            $p1_2 = $p1_1->addChild ( "TitleType", "01" ); /* <!-- 01 - власна назва, 03 - назва оригіналу, 06 - на іншій мові --> */
            $p1_2 = $p1_1->addChild ( "TitleElement" );
            $p1_2->addChild ( "TitleElementLevel", "01" ); /* <!-- рівнень: 01 - книга, 02 - серія,... --> */
            $p1_2->addChild ( "TitleType", "01" );
            /* <!--
                00 - не визначено
                01 - повна назва з книги (титулки)
                02 - ISSN ключова назва серії
                03 - назва на мові оригіналу
                04 - акронім назви або ініціал
                05 - скорочена назва
                06 - назва на іншій мові
                07 - тематична назва випуску журналу
                08 - сформована назва
                10 - назва дистрибютора
                11 - альтернативна назва на обкладинці
                12 - альтернативна назва на звороті
                13 - розширена назва (зазвичай для навчальної літератури)
                14 - альтернативна назва як широко відома
            --> */
            $p1_2->addChild ( "YearOfAnnual", ltrim($year, '0') );
            $p1_3 = $p1_2->addChild ( "TitleText", trim(htmlspecialchars($p->product_name) . ' ' . htmlspecialchars($p->variant_name)) );
            $p1_3->addAttribute( "language", $this->language->iso2 );

            $i = 2;
            foreach ($this->languages as $l) {
                if (isset($p_languages[$p->product_id][$l->id]) && isset($v_languages[$p->variant_id][$l->id])) {
                    $p_lang = $p_languages[$p->product_id][$l->id];
                    $v_lang = $v_languages[$p->variant_id][$l->id];
                    if (0 !== strcmp($p_lang->name, $p->product_name) || 0 !== strcmp($v_lang->name, $p->variant_name)) {
                        $p1_1 = $p1->addChild ( "TitleDetail" );
                        $p1_2 = $p1_1->addChild ( "TitleType", str_pad(++$i, 2, '0', STR_PAD_LEFT) );
                        $p1_2 = $p1_1->addChild ( "TitleElement" );
                        $p1_2->addChild ( "TitleElementLevel", "01" );
                        $p1_2->addChild ( "TitleType", "01" );
                        $p1_3 = $p1_2->addChild ( "TitleText", trim(htmlspecialchars($p_lang->name) . ' ' . htmlspecialchars($v_lang->name)) );
                        $p1_3->addAttribute( "language", $l->iso2 );
                    }
                }
            }

            $i = 0;
            $setting_ids = array('author', 'translator', 'illustrator');
            while (!empty($setting_ids)) {
                $setting_id = array_shift($setting_ids);
                $values = $this->get_feature_values($product_values, $setting_id);
                $setting_id = array($setting_id);
                for ($k = 1; $k < count($values); $k++) {
                    $setting_id[] = "co-" . reset($setting_id);
                }
                while (!empty($values)) {
                    $value = array_shift($values);
                    $p1_1 = $p1->addChild ( "Contributor" );
                    $p1_2 = $p1_1->addChild ( "SequenceNumber", ++$i );
                    /* <!--
                        A01 - автор
                        A02 - співавтор
                        A03 - сценарист
                        A06 - композитор
                        A08 - фотограф
                        A10 - автор ідеї
                        A12 - ілюстратор
                        A24 - автор вступу
                        A35 - кресляр
                        A36 - дизайнер обкладинки
                        A47 - колорист
                        B01 - редактор
                        B06 - перекладач
                        B21 - головний редактор
                        B24 - коректор
                        B29 - науковий редактор
                        C01 - укладник
                        E09 - лектор
                        --> */
                    $id = array_shift($setting_id);
                    preg_match("/^(([a-z]{2}\-)?([a-z]+))$/ui", $id, $matches);
                    switch ($matches[3]) {
                        case 'author':
                            $p1_2 = $p1_1->addChild ( "ContributorRole", empty($matches[2]) ? "A01" : "A02" );
                            break;
                        case 'illustrator':
                            $p1_2 = $p1_1->addChild ( "ContributorRole", "A12" );
                            break;
                        case 'translator':
                            $p1_2 = $p1_1->addChild ( "ContributorRole", "B06" );
                            break;
                    }

                    list($last_name, $first_name) = explode(' ', $value->value);
                    $p1_2 = $p1_1->addChild ( "KeyNames", htmlspecialchars($first_name) );
                    $p1_2->addAttribute( "language", $this->language->iso2 );
                    $p1_2 = $p1_1->addChild ( "NamesBeforeKey", htmlspecialchars($last_name) );
                    $p1_2->addAttribute( "language", $this->language->iso2 );
                    $p1_2 = $p1_1->addChild ( "PersonName", htmlspecialchars($value->value) );
                    $p1_2->addAttribute( "language", $this->language->iso2 );
                }
            }

            $p1->addChild ( "EditionType", "NED" ); // <!-- NED-нове видання, REV-перевидання) --> звідки брати дані. Відповідь - завжди пишемо як нове видання
            $editions = array('uk' => 'Перше видання', 'en' => 'First edition');
            $e = $p1->addChild ( "EditionStatement", isset($editions[$this->language->label]) ? htmlspecialchars($editions[$this->language->label]) : "" );
            $e->addAttribute( "language", $this->language->iso2 );

            foreach ($this->languages as $l) {
                $e = $p1->addChild ( "EditionStatement", isset($editions[$l->label]) ? htmlspecialchars($editions[$l->label]) : "" );
                $e->addAttribute( "language", $l->iso2 );
            }

            $p1_1 = $p1->addChild ( "Language" );
            $p1_1->addChild ( "LanguageRole", "01" );
            $p1_1->addChild ( "LanguageCode", $this->language->iso2 );

            $i = 1;
            foreach ($this->languages as $l) {
                $p1_1 = $p1->addChild ( "Language" );
                $p1_1->addChild ( "LanguageRole", str_pad(++$i, 2, '0', STR_PAD_LEFT) );
                $p1_1->addChild ( "LanguageCode", $l->iso2 );
            }

            // Количество страниц
            $values = $this->get_feature_values($product_values, 'pages');
            $pages = empty($values) ? '' : reset($values)->value;
            if (!empty($pages)) {
                preg_match('/^([\d^\s]+)/ui', $pages, $matches);
                $p1_1 = $p1->addChild ( "Extent" );
                $p1_1->addChild ( "ExtentType", "00" ); /* <!-- 00 - сторінки --> */
                $p1_1->addChild ( "ExtentValue", empty($matches) ? '' : $matches[1] );
                $p1_1->addChild ( "ExtentUnit", "03" );
            }

            $p1_1 = $p1->addChild ( "Subject" );
            $p1_1->addChild ( "SubjectSchemeIdentifier", "20" );
            $p1_1->addChild ( "SubjectCode", trim(htmlspecialchars($p->product_name) . ' ' . htmlspecialchars($p->variant_name)) );

            $product_audience = array();
            if (!empty($p->category_id)) {
                $category = $this->model->categories->get_category(intval($p->category_id));
                if ($category && $category->path) {
                    $categories = array_reverse($category->path);
                    while (empty($product_audience) && !empty($categories)) {
                        $category = array_shift($categories);
                        $product_audience = array_filter($this->audience, function ($pc) use ($category) { return $pc->category_id == $category->id; });
                    }
                }
            }

            $product_audience = empty($product_audience) ? $this->audience : $product_audience;
            $product_audience = empty($product_audience) ? '' : explode('_', reset($product_audience)->value);

            if (!empty($product_audience)) {
                $p1_1 = $p1->addChild ( "Audience" );
                $p1_1->addChild ( "AudienceCodeType", "01" );
                $p1_1->addChild ( "AudienceCodeValue", $product_audience[0] );

                $p1_1 = $p1->addChild ( "Audience" );
                $p1_1->addChild ( "AudienceCodeType", "02" );
                $p1_1->addChild ( "AudienceCodeTypeName", "ua.ubi.AudienceType" );
                $p1_1->addChild ( "AudienceCodeValue", $product_audience[1] );
            }

            $p1 = $item->addChild( "CollateralDetail" );
            $p1_1 = $p1->addChild( "TextContent" );
            $p1_2 = $p1_1->addChild( "TextType", "03" );
            $p1_2 = $p1_1->addChild( "ContentAudience", "00" );
            $p1_2 = $p1_1->addChild( "Text", htmlspecialchars(strip_tags($p->annotation)) );
            $p1_2->addAttribute( "language", $this->language->iso2 );
            $p1_2->addAttribute( "textformat", "06" );

            $p1_1 = $p1->addChild( "SupportingResource" );
            $p1_1->addChild( "ResourceContentType", "34" );
            $p1_1->addChild( "ContentAudience", "00" );
            $p1_1->addChild( "ResourceMode", "06" );
            $p1_2 = $p1_1->addChild( "ResourceVersion" );
            $p1_2->addChild( "ResourceLink", $this->main_url . $this->model->config->product_url . $p->url . $variant_url );

            if (!empty($p_images[$p->product_id])) {
                $product_images = $p_images[$p->product_id];
                $product_image = array_shift($product_images);
                switch (pathinfo($product_image, PATHINFO_EXTENSION)) {
                    case 'gif':
                        $ext = 'D501';
                        break;
                    case 'jpg':
                        $ext = 'D502';
                        break;
                    case 'jpeg':
                        $ext = 'D502';
                        break;
                    case 'png':
                        $ext = 'D503';
                        break;
                    default:
                        $ext = '';
                }
                $p1_1 = $p1->addChild( "SupportingResource" );
                $p1_1->addChild( "ResourceContentType", "01" );
                $p1_1->addChild( "ResourceMode", "03" );
                $p1_2 = $p1_1->addChild( "ResourceVersion" );
                $p1_2->addChild( "ResourceForm", "01" );
                $p1_2->addChild( "ContentAudience", "00" );
                $p1_3 = $p1_2->addChild( "ResourceVersionFeature" );
                $p1_3->addChild( "ResourceVersionFeatureType", "01" );
                $p1_3->addChild( "FeatureValue", $ext );
                $p1_2->addChild( "ResourceLink", $this->model->design->resize_modifier($product_image, 800, 800) );
            }

            if (isset($brand)) {
                $p1 = $item->addChild( "PublishingDetail" );
                $p1_1 = $p1->addChild( "Publisher" );
                $p1_2 = $p1_1->addChild( "PublishingRole", "01" );
                $p1_2 = $p1_1->addChild( "PublisherIdentifier" );
                $p1_2->addChild( "PublisherIDType", "01" );
                $p1_2->addChild( "IDTypeName", "ua.ubi" );
                $p1_2->addChild( "IDValue", "ua.ubi.pub." . ucfirst($this->model->translit(preg_replace('/\s/', '', $brand->name))) );
                $brand_name = $brand->name;
                $p1_3 = $p1_1->addChild ( "PublisherName", htmlspecialchars($brand_name) );
                $p1_3->addAttribute( "language", $this->language->iso2 );
                $brand_translit = $this->model->design->convert_name_modifier($brand->name);
                if (0 !== strcmp($brand_name, $brand_translit)) {
                    $p1_3 = $p1_1->addChild ( "PublisherName", htmlspecialchars($brand_translit) );
                    $p1_3->addAttribute( "language", "eng" );
                }

                $cities = array('uk' => 'Київ', 'en' => 'Kyiv');
                $p1->addChild( "CountryOfPublication", "UA" );
                $p1_1 = $p1->addChild ( "CityOfPublication", isset($cities[$this->language->label]) ? $cities[$this->language->label] : "" );
                $p1_1->addAttribute( "language", $this->language->iso2 );
                foreach ($this->languages as $l) {
                    $p1_1 = $p1->addChild ( "CityOfPublication", isset($cities[$l->label]) ? $cities[$l->label] : "" );
                    $p1_1->addAttribute( "language", $l->iso2 );
                }

                $p1->addChild( "PublishingStatus", "04" );
                $start_date = ltrim($year, '0');
                if (!empty($start_date)) {
                    $p1_1 = $p1->addChild( "PublishingDate" );
                    $p1_2 = $p1_1->addChild( "PublishingDateRole", "01" );
                    $p1_2 = $p1_1->addChild( "Date", $year . '1' );
                    $p1_2->addAttribute( "dateformat", "03" );
                }
            }

            if (isset($this->main_brand)) {
                $p1 = $item->addChild( "ProductSupply" );
                $p1_1 = $p1->addChild( "RegionsIncluded", "WORLD" );
                $p1_1 = $p1->addChild( "SupplyDetail" );
                $p1_2 = $p1_1->addChild( "Supplier" );

                /* <!--
                    00 - Тип джерела запису не визначено
                    01 - Видавець до роздрібного торговця
                    02 - Ексклузивний дистрибютор до роздрібного торговця
                    03 - Неексклузивний дистрибютор до роздрібного торговця
                    04 - Оптовий продавець
                    05 - Торговий агент видавця
                    06 - Дистрибютор до роздрібного торговця
                    07 - Постачальник через друк за замовленням
                    08 - Роздрібний торговець
                    09 - Видавець до кінцевого покупця
                    10 - Ексклузивний дистрибютор до кінцевого покупця
                    11 - Неексклузивний дистрибютор до кінцевого покупця
                    12 - Дистрибютор до кінцевого покупця
                    13 - Ексклузивний дистрибютор до роздрібного торговця або кінцевого покупця
                    14 - Неексклузивний дистрибютор до роздрібного торговця або до кінцевого покупця
                    15 - Дистрибютор до до роздрібного торговця або кінцевого покупця
                    --> */

                if (isset($brand) && 0 !== strcmp($this->main_brand->id, $brand->id)) {
                    $p1_3 = $p1_2->addChild( "SupplierRole", "08" );
                } else {
                    $p1_3 = $p1_2->addChild( "SupplierRole", "01" );
                }

                $p1_3 = $p1_2->addChild( "SupplierIdentifier" );
                $p1_4 = $p1_3->addChild( "SupplierIDType", $this->sender['type_id'] );
                $p1_4 = $p1_3->addChild( "IDValue", $this->sender['id'] );

                $p1_3 = $p1_2->addChild ( "SupplierName", htmlspecialchars($this->main_brand->name) );
                $p1_3->addAttribute( "language", $this->language->iso2 );

                $p1_1->addChild ( "ProductAvailability", $p->stock > 0 ? "21" : "09" );

                if (!empty($p->start_date)) {
                    $value = empty($p->start_date) ? 'now' : $p->start_date;
                    $p1_2 = $p1_1->addChild( "SupplyDate" );
                    $p1_2->addChild( "SupplyDateRole", "50" );
                    $p1_2->addChild( "Date", date('Ymd', strtotime($value)) );
                    $p1_2->addAttribute( "dateformat", "YYYYMMDD" );
                }

                $p1_2 = $p1_1->addChild( "Stock" );
                $p1_2->addChild( "OnHand", $p->stock );

                if (isset($this->currencies[$p->currency_id])) {
                    $currency = $this->currencies[$p->currency_id];
                } else {
                    $currency = $this->main_currency;
                }

                $p1_2 = $p1_1->addChild( "Price" );
                $p1_2->addChild( "PriceType", "04" );
                $p1_2->addChild( "PriceQualifier", "00" );
                $p1_2->addChild( "PriceAmount", number_format($this->model->money->convert($p->price, $currency->id, false), 2, '.', '') );

                $value = empty($start_date) ? 'now' : $start_date;
                $p1_3 = $p1_2->addChild( "PriceDate" );
                $p1_3->addChild( "PriceDateRole", "14" );
                $p1_3->addChild( "Date", date('Ymd', strtotime($value)) );
            }
        }

        $labels = (array)$this->model->settings->onix_export_products_labels;
        $label_id = empty($labels) ? array(0) : $labels;
        $labels = array_filter($this->model->orderlabels->get_labels(), function ($l) use ($label_id) { return in_array($l->id, $label_id); });
        $labels = array_values($labels);

        $result->variant_id = array_map(function ($v) { return $v->variant_id; }, $products);
        $result->label_id = array_map(function ($l) { return $l->id; }, $labels);
        $result->data = preg_replace("/\n|\r/u", '', $xml->asXML());
        return $result;
    }

}