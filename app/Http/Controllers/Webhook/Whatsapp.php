<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Jobs\AiWhatsappReplyJob;
use App\Jobs\GuestAssistantJob;
use App\Jobs\MeharBotJob;
use App\Jobs\SendWhatsappMessageJob;
use App\Models\AiSettings;
use App\Models\User;
use App\Services\CrmServer;
use App\Services\MeharBot;
use App\Services\WhatsappGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Fork-only: incoming chats from the built-in WhatsApp gateway.
 * Root numbers (Settings > AI assistant) act as the instance owner; root actions still need the access password.
 * Other senders whose profile phone number matches a user get read-only dashboard data.
 * Everyone else shows in the CRM while it runs, and its bots answer the contacts saved there (CrmServer::botMayAnswer).
 * The answer's "crm" tells the gateway what to do: "answer" passes the message to the CRM, "show" only lets the CRM show it because
 * the panel or StoryFrame answers, and without it the CRM never sees it (root commands, and loan bot chats with their passwords and OTPs).
 * Without the CRM they chat with the owner's personal assistant (GuestAssistantJob), which passes their messages on to the owner.
 */
class Whatsapp extends Controller
{
    private const MAIN_MENU = '📋 *Main menu*';

    private const VIDEO_START = '🎬 *Video generation*';

    public function __invoke(Request $request, WhatsappGateway $gateway, CrmServer $crm): JsonResponse
    {
        abort_unless($gateway->isValidSecret($request->header('X-Whatsapp-Secret')), 401);

        $number = preg_replace('/\D/', '', (string) $request->input('number'));
        $body = trim((string) $request->input('body'));
        $id = (string) $request->input('id');
        $media = is_array($request->input('media')) ? $request->input('media') : null;
        if (strlen($number) < 10 || $id === '' || ! Cache::add('whatsapp-message:'.$id, true, now()->addDay())) {
            return response()->json(['ok' => true]);
        }

        $root = AiSettings::current()->isRootNumber($number);
        $show = $root ? ['ok' => true] : ['ok' => true, 'crm' => 'show'];
        $session = MeharBot::wants($number, '');
        if (self::mainMenu($number, $body)) {
            return response()->json($session ? ['ok' => true] : $show);
        }
        // "1" is main menu option 1 (loan services), unless it answers a menu the CRM just sent.
        if ($body === '1' && ! $session && ! (! $root && $request->boolean('crm_menu') && $crm->botMayAnswer($number))) {
            $body = 'login';
        }

        // Mehar Advisory dashboard users: "login" starts the bot, and it keeps the chat while the session lasts.
        if (MeharBot::wants($number, $body)) {
            if ($body === '' && ! $media) {
                return response()->json(['ok' => true]);
            }
            MeharBotJob::dispatch($number, mb_substr($body, 0, 2000), $media ? array_intersect_key($media, array_flip(['id', 'mimetype', 'filename', 'size'])) : null);

            return response()->json($session ? ['ok' => true] : $show); // Without a session this is just the word "login".
        }
        $user = $root ? self::owner($number) : self::userForNumber($number);
        $bot = $root || $user ? null : $crm->botMayAnswer($number);
        if ($bot !== null) {
            return response()->json(['ok' => true, 'crm' => $bot ? 'answer' : 'show']);
        }
        if ($body === '') {
            return response()->json($show);
        }

        if ($user) {
            AiWhatsappReplyJob::dispatch($user->id, $number, mb_substr($body, 0, 8000), readOnly: ! $root);
        } else {
            GuestAssistantJob::dispatch($number, mb_substr($body, 0, 3000));
        }

        return response()->json($show);
    }

    /**
     * The number is shared with StoryFrame (video bot, its own WAHA link), for STORYFRAME_WHATSAPP_NUMBERS only. Loan services are the default; "2" or "video" hands the chat
     * to StoryFrame and we stay silent until "0"/"menu". StoryFrame reads these two messages (the first line must stay the same there).
     * Returns true when the message was handled here.
     */
    private static function mainMenu(string $number, string $body): bool
    {
        $last10 = substr($number, -10);
        if (! collect(AiSettings::numbers(config('services.storyframe.numbers')))->contains(fn (string $n) => substr($n, -10) === $last10)) {
            return false; // video is only for the numbers in STORYFRAME_WHATSAPP_NUMBERS; everyone else keeps the loan bot as before
        }
        $video = 'whatsapp-video:'.$number;
        $command = strtolower($body);
        $menu = in_array($command, ['0', 'menu'], true) || (in_array($command, ['hi', 'hello', 'hey', 'start'], true) && ! MeharBot::wants($number, ''));
        if (Cache::has($video)) {
            if (! $menu && $command !== 'exit') {
                Cache::put($video, true, now()->addDay()); // StoryFrame answers

                return true;
            }
            Cache::forget($video);
            $menu = true;
        }
        if ($command === 'video' || ($command === '2' && ! MeharBot::wants($number, ''))) {
            Cache::put($video, true, now()->addDay());
            SendWhatsappMessageJob::dispatch($number, self::VIDEO_START."\nTell me your story, for example: _a 30-second rooftop movie at night in Hindi_.\nSend *help* for commands, *0* for the main menu.");

            return true;
        }
        if ($menu) {
            SendWhatsappMessageJob::dispatch($number, self::MAIN_MENU."\nChoose a service.\n\n1️⃣ Loan services (Mehar Advisory)\n2️⃣ Video generation (StoryFrame AI)\n\n_Reply with 1 or 2_");

            return true;
        }

        return false;
    }

    /** The instance admin with this phone number, else the root user. */
    private static function owner(string $number): ?User
    {
        $user = self::userForNumber($number);

        return $user?->isInstanceAdmin() ? $user : User::find(0);
    }

    /** Matches on the last 10 digits, so +91 98765 43210 and 9876543210 are the same number. */
    public static function userForNumber(string $number): ?User
    {
        $last10 = substr($number, -10);

        return User::query()->whereNotNull('phone')->get()
            ->first(fn (User $user) => substr(preg_replace('/\D/', '', (string) $user->phone), -10) === $last10);
    }
}
