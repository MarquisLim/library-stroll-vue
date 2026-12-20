<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>LibraryStroll · Исследования</title>
<style>{!! file_get_contents(resource_path('css/research.css')) !!}</style>
</head>
<body>
<header><div class="shell top">
    <div class="brand"><svg width="32" height="32" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="10" fill="#087054"/><path d="M13 21c0-4-4-4-4-9a7 7 0 0 1 14 0c0 5-4 5-4 9zm1 4h4m-2-5v-6m-3-2 3 3 3-3" fill="none" stroke="white" stroke-width="2" stroke-linecap="round"/></svg>Library<span>Stroll</span></div>
    @unless($offline)<a class="minor" href="/dashboard">← В кабинет</a>@endunless
    <div class="actions"><button id="theme" type="button" aria-label="Переключить тему">◐ Тема</button>
    <button id="print" class="minor">Печать</button>
    @unless($offline)<details class="minor"><summary>Экспорт ↓</summary><div>
        @foreach(['html'=>'Автономный HTML','csv'=>'Таблицы CSV','json'=>'Данные JSON'] as $format=>$title)
            <a href="/admin/research/export/{{ $format }}" download>{{ $title }}</a>
        @endforeach
    </div></details>@endunless
    <button id="present" aria-pressed="false">Для защиты</button></div>
</div></header>
<main class="shell">
    <div class="intro"><div><p class="eyebrow">Исследования · LibraryStroll</p><h1>Поиск по изображениям</h1></div>
        <span id="stamp"></span></div>
    <nav aria-label="Разделы исследования">
        <button data-tab="search">Поиск</button><button data-tab="meta">Метаданные</button>
        <button data-tab="collections">Коллекции</button><button data-tab="time">Время и ошибки</button>
    </nav>
    <div id="filters" class="minor">
        <label>Запуск<select id="run"></select></label><label>Язык<select id="lang"></select></label>
        <label>Метод<select id="method"></select></label><label>Выборка<select id="sample"></select></label>
    </div>
    <section id="panel" aria-live="polite"></section>
    <p id="foot" class="minor"></p>
</main>
<script type="application/json" id="report">{!! json_encode($publication, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
<script>{!! file_get_contents(resource_path('js/research.js')) !!}</script>
</body></html>
