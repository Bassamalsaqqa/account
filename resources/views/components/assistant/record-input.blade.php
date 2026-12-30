@props(['field', 'line' => false, 'change' => false])

@php
    $path = $line ? "i + '-{$field}'" : "'{$field}'";
    $model = ($line ? 'line.' : ($change ? 'recordForm.changes.' : 'recordForm.')).$field;
@endphp

<x-text-input {{ $attributes }}
    x-model="{{ $model }}"
    x-bind:data-record-field="{{ $path }}"
    x-bind:aria-invalid="recordProblem === ({{ $path }}) ? 'true' : null"
    x-bind:aria-describedby="recordProblem === ({{ $path }}) ? $id('record-error', {{ $path }}) : null"
    @input="clearRecordProblem({{ $path }})" />
<small class="aw-error" x-show="recordProblem === ({{ $path }})"
       x-bind:id="$id('record-error', {{ $path }})" x-text="recordProblem === ({{ $path }}) ? labels.error[error] : ''"></small>
