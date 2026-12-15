@extends('errors.layout')
@section('code', '500')
@section('icon', 'bi-exclamation-octagon')
@section('title', 'Something went wrong')
@section('message', 'An unexpected error occurred on our side. Please try again, or contact support if it keeps happening.')
@if (config('app.debug') && isset($exception) && $exception->getMessage())
    @section('detail', $exception->getMessage())
@endif
@section('actions')
    <button type="button" class="btn btn-primary px-4" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> Try again</button>
    <a href="{{ url('/') }}" class="btn btn-outline-primary"><i class="bi bi-house"></i> Back to Dashboard</a>
@endsection
