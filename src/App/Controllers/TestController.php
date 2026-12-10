<?php
namespace Vinted\Controllers;

use Vinted\Core\Request;
use Vinted\Core\Response;

class TestController
{
    public function test(Request $request): void
    {
        Response::success(null, 'Initiation réussie');
    }
}