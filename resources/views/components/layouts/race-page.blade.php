@props(['race' => null, 'title' => null, 'description' => null, 'ogImage' => null, 'noindex' => false])
@include('layouts.race', ['slot' => $slot, 'race' => $race, 'title' => $title, 'description' => $description, 'ogImage' => $ogImage, 'noindex' => $noindex])
