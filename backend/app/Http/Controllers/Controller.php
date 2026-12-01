<?php

namespace App\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    use ApiResponse, AuthorizesRequests;

    protected function sendResponse($success, $message, $data = null, $status = 200)
    {
        if ($success) {
            return $this->successResponse($message, $data, $status);
        }

        return $this->errorResponse($message, $data, $status);
    }
}
