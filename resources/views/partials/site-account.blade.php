{{-- The wizard's own part of the header: who is signed in, or the way back in. --}}
@auth
    @unless (auth()->user()->isAdmin())
        <span class="inline-flex min-w-0 max-w-[16rem] items-center gap-2 text-sm text-slate-300">
            <x-sw-icon name="user" class="h-4 w-4 shrink-0 text-indigo-400" /> <span class="truncate">{{ auth()->user()->email }}</span>
        </span>
    @endunless
@else
    <a href="{{ route('login') }}" class="text-sm font-semibold text-indigo-400 underline-offset-4 hover:underline">Already started?</a>
@endauth
