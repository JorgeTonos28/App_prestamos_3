<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ ($page['props']['settings']['color_theme'] ?? 'default') === 'carolina' || ($page['props']['settings']['color_theme'] ?? 'default') === 'pinky' ? 'carolina' : 'default' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        @if(isset($page['props']['settings']['favicon_path']))
            <link rel="icon" href="{{ $page['props']['settings']['favicon_path'] }}" type="image/x-icon">
        @else
            <link rel="icon" href="/favicon.ico">
        @endif

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @routes
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased" data-theme="{{ ($page['props']['settings']['color_theme'] ?? 'default') === 'carolina' || ($page['props']['settings']['color_theme'] ?? 'default') === 'pinky' ? 'carolina' : 'default' }}">
        @inertia
    </body>
</html>
