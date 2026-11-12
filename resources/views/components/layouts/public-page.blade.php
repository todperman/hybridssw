@props(['title' => null, 'description' => null])
@include('layouts.public', ['slot' => $slot, 'title' => $title, 'description' => $description])
