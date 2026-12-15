@extends('errors.layout')
@section('code', '419')
@section('icon', 'bi-hourglass-split')
@section('title', 'Session expired')
@section('message', 'Your session has expired. Please reload the page and try again.')
@section('actions')
    <button type="button" class="btn btn-primary px-4" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> Reload</button>
    <a href="{{ url('/login') }}" class="btn btn-outline-primary"><i class="bi bi-box-arrow-in-right"></i> Sign in</a>
@endsection
