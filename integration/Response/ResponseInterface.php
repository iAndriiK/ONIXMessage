<?php
/*
 * Author: Andrii K (andrey.kovt@gmail.com)
 * Date: 22.12.2025
 * Time: 13:37:39
 */

namespace ONIXMessage\Response;

interface ResponseInterface {

    public function add_header($header);

    public function set_content($content);

    public function send();

}