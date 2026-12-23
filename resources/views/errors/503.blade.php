{{-- Page affichée par « php artisan down ». Les dates sont écrites en dur : les mettre à jour à chaque maintenance. --}}
@extends('errors.layout')

@section('code')
503
@endsection

@section('titre')
Plateforme temporairement indisponible
@endsection

@section('entete')
<img src="{{ asset('frontend/images/logo-me.jpg') }}" alt="Maison de l’Entreprise du Burkina Faso" class="logo">
@endsection

@section('message')
La plateforme est indisponible <strong>du 23 au 28 décembre 2026 inclus</strong>, pour travaux de modernisation. Les usagers pourront continuer à accomplir leurs formalités auprès des guichets physiques des CEFORE, aux jours et heures habituels d’ouverture.
@endsection

{{-- Aucun bouton : toutes les pages du site sont fermées pendant la maintenance. --}}
@section('actions')
@endsection
