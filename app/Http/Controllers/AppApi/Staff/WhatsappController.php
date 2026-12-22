<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\Api\WaCampaignController;
use App\Http\Controllers\Api\WaConversationController;
use App\Http\Controllers\Api\WaConversationMessageController;
use App\Http\Controllers\Api\WaTemplateController;
use App\Models\WaConversation;
use Illuminate\Http\Request;

class WhatsappController extends BaseApiController
{
    public function conversations(Request $request, WaConversationController $controller)
    {
        return $controller->index($request);
    }

    public function show(Request $request, WaConversation $conversation, WaConversationController $controller)
    {
        return $controller->show($request, $conversation);
    }

    public function sendMessage(Request $request, WaConversation $conversation, WaConversationMessageController $controller)
    {
        return $controller->store($request, $conversation);
    }

    public function sendMedia(Request $request, WaConversation $conversation, WaConversationMessageController $controller)
    {
        return $controller->storeMedia($request, $conversation);
    }

    public function campaigns(Request $request, WaCampaignController $controller)
    {
        return $controller->index($request);
    }

    public function templates(Request $request, WaTemplateController $controller)
    {
        return $controller->index($request);
    }
}
