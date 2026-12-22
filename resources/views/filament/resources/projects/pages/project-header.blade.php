<header
    class="fi-header sticky top-16 z-10 bg-white/95 py-4 backdrop-blur dark:bg-gray-950/95"
>
    <div class="flex w-full items-center justify-between gap-4">

        {{-- Heading block (left side) --}}
        <div class="min-w-0">
            @if (filled($heading))
                <h1 class="fi-header-heading">
                    {{ $heading }}
                </h1>
            @endif

            @if (filled($subheading))
                <p class="fi-header-subheading">
                    {{ $subheading }}
                </p>
            @endif
        </div>

        {{-- Right side: project sub-links + page actions --}}
        <div class="flex flex-col items-end gap-6 shrink-0">

            {{-- Sub-page text links: topbar on desktop, compact fallback here on smaller screens. --}}
            @if(isset($subLinks) && count($subLinks))
                @include('filament.resources.projects.pages.project-sub-navigation', [
                    'links' => $subLinks,
                    'class' => 'lg:hidden',
                ])
            @endif

            {{-- Header actions (Details, Revisions, Areas, Schedule PDF) --}}
            @if ($actions)
                <div class="fi-header-actions-ctn">
                    <x-filament::actions
                        :actions="$actions"
                        :alignment="$actionsAlignment"
                    />
                </div>
            @endif

        </div>
    </div>
    <div aria-hidden="true" style="pointer-events: none; position: absolute; top: 100%; left: 0; width: 100%; height: 56px; background: linear-gradient(to bottom, rgba(0, 0, 0, 0.45), rgba(0, 0, 0, 0.24) 55%, rgba(0, 0, 0, 0.12) 80%, transparent)"></div>
</header>
