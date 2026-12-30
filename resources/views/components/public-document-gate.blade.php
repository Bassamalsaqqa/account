@props(['title'])

<main class="min-h-svh flex flex-col justify-center p-4 wrap-anywhere">
    <section class="mx-auto w-full max-w-md space-y-4 rounded-card bg-surface p-5 sm:p-6">
        <x-native-submit-status />
        <h1 class="text-xl font-bold text-text-primary">{{ $title }}</h1>
        {{ $slot }}
    </section>
</main>
