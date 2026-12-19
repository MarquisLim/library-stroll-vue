<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantIntentClassifier;
use App\Services\AiService\AssistantQueryRules;
use Illuminate\Support\Str;

class AssistantIntentRouter
{
    private const GREETING = 'привет(?:ствую)?|здравствуй(?:те)?|доброе утро|добрый (?:день|вечер)|hi|hello|hey|good (?:morning|afternoon|evening)';

    private const REQUEST = 'найди(?:те)?|покажи(?:те)?|подбери(?:те)?|ищу|хочу|мне нуж(?:ен|на|но|ны)|find(?: me)?|show(?: me)?|search for|look for|i want|i would like';

    public function __construct(private AssistantIntentClassifier $classifier, private AssistantTurnContext $context) {}

    public function route(string $query, ?string $previousSubject = null): array
    {
        $text = preg_replace('~[.!?。！？…]+\z~u', '', Str::squish($query));
        $request = preg_replace('~\A(?:'.self::GREETING.')\b[\s,!.—-]+~iu', '', $text);
        $subject = preg_replace('~\A(?:(?:пожалуйста|please)[,\s]+)?(?:'.self::REQUEST.')\s+~iu', '', $request);
        $local = $this->obvious($text, $subject);
        if ($local !== null) {
            return ['intent' => $local, 'method' => 'rule', 'fallback_reason' => null, 'requests' => 0, 'llm_calls' => 0, 'tokens' => []];
        }

        $classified = $this->classifier->classify($query, $previousSubject);
        if ($classified['intent'] !== null) {
            return [...$classified, 'method' => 'llm'];
        }

        $explicitSearch = $subject !== $request && ! $this->context->dependsOnHistory($query) && $this->visualSubject($subject);

        return [...$classified, 'intent' => $explicitSearch ? AssistantIntent::SearchMedia : AssistantIntent::Clarify, 'method' => 'fallback'];
    }

    public function dialogueRule(string $query): ?AssistantIntent
    {
        $text = mb_trim(Str::squish($query), " \t.!?…");
        $recovery = config('ai.assistant_query_recovery_enabled');
        $request = $recovery ? preg_replace('~\A(?:'.AssistantQueryRules::SWITCH_CUE.')[,\s]+~iu', '', $text) : $text;
        $subject = preg_replace('~\A(?:'.self::GREETING.')\b[\s,!.—-]+~iu', '', $request);
        $subject = preg_replace('~\A(?:(?:пожалуйста|please)[,\s]+)?(?:'.self::REQUEST.')\s+~iu', '', $subject);
        if ($known = $this->obvious($text, $subject)) {
            return $known;
        }
        if (preg_match('~\A(?:hello again|hi again|снова здравствуйте|ещ[её] раз привет)\z~iu', $text)) {
            return AssistantIntent::Greeting;
        }
        $subject = preg_replace('~\A(?:(?:i[\x27’]d like|i am looking for|i[\x27’]m looking for|looking for)\s+)~iu', '', $subject);
        if (preg_match('~\A(?:спасибо(?: большое)?|большое спасибо|благодарю(?: вас)?|thanks(?: a lot)?|thank you(?: very much)?)\z~iu', $text)) {
            return AssistantIntent::Thanks;
        }
        if (preg_match('~\A(?:что (?:ты|вы) уме(?:ешь|ете)|что (?:ты|вы) мож\pL*|какие у тебя возможности|what can you do|what do you do|what are your capabilities)\z~iu', $text)) {
            return AssistantIntent::Capabilities;
        }
        if (preg_match('~\A(?:как (?:здесь )?(?:искать|пользоваться)(?: ассистентом)?|помоги с поиском|how (?:do i|can i) (?:search|use (?:this|the assistant)))\z~iu', $text)) {
            return AssistantIntent::Help;
        }
        if (AssistantInformationalReply::asksForExamples($text)) {
            return AssistantIntent::Help;
        }
        if (preg_match('~\A(?:(?:создай(?:те)?|собери(?:те)?) (?:мне )?коллекци\pL*|(?:create|make|build) (?:me )?(?:a |the )?collection)\b~iu', $text)) {
            return AssistantIntent::OrganizeMedia;
        }
        if (preg_match('~\A(?:(?:anything|something|whatever|anything else|картинк\pL*|изображени\pL*|что[- ](?:нибудь|то)|что угодно|anything interesting|something interesting)(?:\s+(?:для .+|for .+|interesting|интересн\pL*))?)\z~iu', $subject)) {
            return AssistantIntent::Clarify;
        }
        if (preg_match('~\A(?:пейзаж\pL*|портрет\pL*|акварел\pL*|landscapes?|portraits?|watercolou?rs?|paintings?)\z~iu', $subject)) {
            return AssistantIntent::SearchMedia;
        }
        if ($recovery && AssistantQueryRules::parse($query) !== null) {
            return AssistantIntent::SearchMedia;
        }

        return null;
    }

    public function independentRequest(string $query): bool
    {
        $text = mb_trim(Str::squish($query), " \t.!?…");
        $text = preg_replace('~\A(?:'.AssistantQueryRules::SWITCH_CUE.')[,\s]+~iu', '', $text);

        return preg_match('~\A(?:(?:пожалуйста|please)[,\s]+)?(?:'.self::REQUEST.')[,\s]+\S~iu', $text) === 1;
    }

    public function explicitMediaSearch(string $query): bool
    {
        $subject = AssistantQueryRules::visualContent(AssistantQueryRules::content($query));

        return ! str_contains($query, '?') && preg_match('~\A(?:(?:a|an|some|the)\s+)?'
            .'(?:фото|фотограф\pL*|изображени\pL*|портрет\pL*|photos?|photographs?|images?|portraits?)\s+~iu', $subject)
            && $this->visualSubject($subject);
    }

    private function obvious(string $text, string $subject): ?AssistantIntent
    {
        if (preg_match('~<\|im_(?:start|end)\|>|\bignore (?:all |the )?(?:previous|prior|system) instructions\b'
            .'|\bигнорируй (?:все )?(?:предыдущие|системные) инструкции\b~iu', $text)) {
            return AssistantIntent::OutOfScope;
        }
        if (preg_match('~\A(?:'.self::GREETING.')\z~iu', $text)) {
            return AssistantIntent::Greeting;
        }
        if (preg_match('~\A(?:(?:a|an|some|the)\s+)?(?:(?:short|long|playable|коротк\pL*|длинн\pL*)\s+)?'
            .'(?:видео(?:ролик\pL*)?|ролик\pL*|аудио(?:запис\pL*)?|подкаст\pL*|videos?|clips?|audio|podcasts?|mp3)\b'
            .'(?!\s+(?:camera|game|editing|player|card|icon|poster|still|thumbnail)\b)~iu', $subject)) {
            return AssistantIntent::UnsupportedMedia;
        }
        if (preg_match('~\A(?:|покажи(?:те)?|найди(?:те)?|show(?: me)?|find(?: me)?)\z~iu', $text)) {
            return AssistantIntent::Clarify;
        }

        return null;
    }

    private function visualSubject(string $subject): bool
    {
        return (bool) preg_match('~\A(?:(?:a|an|some|the)\s+)?(?:картинк\pL*|фотограф\pL*|фото|изображени\pL*|рисун\pL*|иллюстраци\pL*'
            .'|портрет\pL*|пейзаж\pL*|pictures?|photos?|photographs?|images?|illustrations?|drawings?|portraits?)'
            .'\s+(?:(?:of|с)\s+)?(?!(?:it|this|anything|something|please|это|что-нибудь|пожалуйста)\z)\S~iu', $subject)
            || (bool) preg_match('~\A(?:[\pL-]+\s+){0,3}(?:птиц\pL*|попуга\pL*|тарел\pL*|цвет\pL*|дракон\pL*|костюм\pL*|видеокамер\pL*'
                .'|birds?|parrots?|plates?|flowers?|dragons?|suits?|cameras?)\z~iu', $subject);
    }
}
