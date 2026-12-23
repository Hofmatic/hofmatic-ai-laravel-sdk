@props(['mode' => 'embedded', 'name' => config('hofmatic-ai.chat_name')])
@if(config('hofmatic-ai.chat_enabled') && ($actor = auth(config('hofmatic-ai.chat_guard'))->user()) && \Hofmatic\AI\Chat\ChatPermissions::forUser($actor)->allows('chat'))
    @once
        <link rel="stylesheet" href="{{ route('hofmatic-ai.chat.asset', ['file' => 'chat.css'], false) }}">
        <script type="module" src="{{ route('hofmatic-ai.chat.asset', ['file' => 'chat.js'], false) }}"></script>
    @endonce
    <div {{ $attributes->class('hf-chat') }} data-hofmatic-chat="{{ $mode }}"
         data-name="{{ $name }}" data-endpoint="{{ route('hofmatic-ai.chat.command', absolute: false) }}" data-csrf="{{ csrf_token() }}">
        <noscript>Schakel JavaScript in om de chat te gebruiken.</noscript>
    </div>
@endif
