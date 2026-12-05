<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Chatbot\ChatSwitch;
use Illuminate\Http\Request;

/** admin › دستیار هوشمند (super-admin): turns the storefront shopping assistant on or off. See App\Services\Chatbot\ChatSwitch. */
class ChatbotApiController extends Controller
{
    public function index()
    {
        return response()->json([
            'enabled' => ChatSwitch::on(),
            'configured' => ChatSwitch::configured(),
            'model' => (string)config('chatbot.model'),
            'dailyBudget' => (float)config('chatbot.limits.daily_budget_usd'),
        ]);
    }

    public function save(Request $request)
    {
        $request->validate(['enabled' => 'required|boolean'], ['enabled.*' => 'وضعیت دستیار معتبر نیست.']);
        $On = $request->boolean('enabled');
        ChatSwitch::save($On);
        return response()->json(['success' => $On
            ? 'دستیار هوشمند روشن شد و تا چند لحظه‌ی دیگر روی سایت در خدمت مشتریان است.'
            : 'دستیار هوشمند خاموش شد؛ تا چند لحظه‌ی دیگر از سایت برداشته می‌شود.']);
    }
}
