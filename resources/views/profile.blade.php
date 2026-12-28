<x-app-layout>
    <x-settings-shell active-section="profile">
        <div class="space-y-5">
            <div class="grid grid-cols-1 gap-4 wrap-anywhere xl:grid-cols-2
                [&_button]:max-w-full [&_button]:wrap-anywhere lg:[&_:focus]:scroll-mt-[72px]">
                <section class="rounded-card bg-surface p-[min(1rem,5vw)] sm:p-5">
                    <livewire:profile.update-profile-information-form />
                </section>

                <section class="rounded-card bg-surface p-[min(1rem,5vw)] sm:p-5">
                    <livewire:profile.update-password-form />
                </section>

                <section class="rounded-card bg-surface p-[min(1rem,5vw)] sm:p-5 xl:col-span-2">
                    @include('profile.two-factor-authentication')
                </section>

                <section class="rounded-card bg-surface p-[min(1rem,5vw)] sm:p-5 xl:col-span-2">
                    <div class="max-w-xl">
                        <livewire:profile.delete-user-form />
                    </div>
                </section>
            </div>
        </div>
    </x-settings-shell>
</x-app-layout>
