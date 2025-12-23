<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 13:03:20
 */

namespace ONIXMessage\Export\ExportFactory;

interface ExportFactoryInterface {
    public function create_export($model);
}
