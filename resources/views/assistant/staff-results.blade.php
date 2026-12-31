<template x-if="staffResults">
    <div>
        <p role="status" tabindex="-1" x-ref="staffResults">
            <span x-show="!staffResults.matches.length">{{ $st['no_matches'] }}</span>
            <span x-show="staffResults.matches.length">{{ $st['choose_employee'] }}</span>
            <span x-show="staffResults.more">{{ $st['more_matches'] }}</span>
        </p>
        <ul class="grid gap-2">
            <template x-for="person in staffResults.matches" :key="person.id">
                <li>
                    <x-secondary-button class="w-full flex-wrap whitespace-pre-wrap [overflow-wrap:anywhere]" @click="chooseStaff(person.id)">
                        <bdi x-text="person.label"></bdi>
                        <bdi x-text="person.code"></bdi>
                    </x-secondary-button>
                </li>
            </template>
        </ul>
    </div>
</template>
