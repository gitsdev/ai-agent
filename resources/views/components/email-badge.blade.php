@props(['classification'])
@php $c = $classification instanceof \App\Enums\EmailClassification ? $classification : \App\Enums\EmailClassification::from($classification); @endphp
<x-badge :color="$c->color()" title="{{ match($c->value) { 'published' => 'Found on a public source', 'inferred' => 'Generated from a company email pattern: NOT confirmed', 'verified' => 'Confirmed through a permitted verification process', default => 'No reliable email' } }}">{{ $c->label() }}</x-badge>
