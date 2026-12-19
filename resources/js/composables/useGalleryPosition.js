import { onBeforeUnmount, onMounted, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

// Inertia clears remembered state on F5. Keep only IDs and geometry in this tab,
// never artwork data. A fresh navigation to a shared URL starts at the top.
export function useGalleryPosition(grid) {
    const viewer = usePage().props.auth?.user?.id ?? 'guest'
    const key = ['gallery', viewer, location.pathname + location.search].join(':')
    const entry = window.navigation?.currentEntry?.key ?? 'tab'
    const storageKey = key + ':' + entry
    const viewerKey = ['gallery-viewer', location.pathname + location.search, entry].join(':')
    const navigation = performance.getEntriesByType('navigation')[0]?.type
    let saved = router.restore(key)
    if (!saved && ['reload', 'back_forward'].includes(navigation)) {
        try { saved = JSON.parse(sessionStorage.getItem(storageKey)) } catch { /* storage disabled */ }
    }
    // Even without our snapshot the browser can replay an absolute scrollY
    // for another account. Cancel that jump with the same interruptible path.
    try {
        const previous = sessionStorage.getItem(viewerKey)
        if (previous !== null && previous !== String(viewer)) {
            saved = { top: true }
            router.remember(null, key)
            sessionStorage.removeItem(storageKey)
        }
        sessionStorage.setItem(viewerKey, String(viewer))
    } catch { /* storage disabled */ }
    const targetPage = ref(saved?.page || 1)
    let loadedPage = 1
    const cards = () => [...(grid.value?.querySelectorAll('[data-work]') ?? [])]
    let timer, frame, clicked, disposed, restoring

    // Scroll events alone may be browser/Inertia restoration. Only explicit input
    // cancels the target, and regular infinite scrolling remains enabled.
    const intent = new AbortController()
    function cancel(event) {
        if (!saved) return
        if (event.type === 'keydown' && !['Tab', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight',
            'PageUp', 'PageDown', 'Home', 'End', ' '].includes(event.key)) return
        // Retrying the interrupted load explicitly continues the same return.
        if (['pointerdown', 'focusin'].includes(event.type) && event.target.closest?.('[data-gallery-retry]')) return
        if (event.type === 'focusin' && event.target === document.body) return
        intent.abort()
        cancelAnimationFrame(frame)
        saved = null
        targetPage.value = 1
        router.remember(null, key)
        try { sessionStorage.removeItem(storageKey) } catch { /* storage disabled */ }
        scroll()
    }

    function remember(event) {
        if (saved || !grid.value) return
        const link = event?.target?.closest?.('a[data-work]')
        if (event?.type === 'click' && (!link || event.ctrlKey || event.metaKey || event.shiftKey)) return
        const links = cards()
        const visible = el => {
            const box = el.closest('article').getBoundingClientRect()
            return box.bottom > 90 && box.top < innerHeight
        }
        const focused = document.activeElement
        const active = link || (links.includes(focused) && visible(focused) ? focused : links.find(visible))
        if (!active) {
            if (window.scrollY === 0) {
                router.remember(null, key)
                try { sessionStorage.removeItem(storageKey) } catch { /* storage disabled */ }
            }
            return
        }
        const index = links.indexOf(active)
        const snapshot = {
            id: active.dataset.work, index, page: loadedPage,
            offset: active.getBoundingClientRect().top, width: innerWidth,
            next: links[index + 1]?.dataset.work, previous: links[index - 1]?.dataset.work,
        }
        if (link) clicked = true
        clearTimeout(timer)
        router.remember(snapshot, key)
        try { sessionStorage.setItem(storageKey, JSON.stringify(snapshot)) } catch { /* optional */ }
    }

    function restore(page) {
        loadedPage = page
        if (!saved || restoring) return
        restoring = true
        // Browser and Inertia both restore absolute scroll on initial navigation.
        // Wait for that jump and the final font metrics before positioning the card.
        async function align() {
            await document.fonts?.ready
            if (disposed || !saved) return
            frame = requestAnimationFrame(() => {
                frame = requestAnimationFrame(position)
            })
        }
        if (document.readyState === 'complete') align()
        else window.addEventListener('load', align, { once: true, signal: intent.signal })

        function position() {
            if (!saved) return
            intent.abort()
            if (saved.top) {
                window.scrollTo({ top: 0, behavior: 'instant' })
                saved = null
                return
            }
            const links = cards()
            const match = [saved.id, saved.next, saved.previous].map(id => links.find(el => el.dataset.work === id)).find(Boolean)
                || links[Math.min(saved.index, links.length - 1)]
            if (match) {
                const offset = saved.width !== innerWidth && (saved.offset > innerHeight - 60 || saved.offset < 65) ? 100 : saved.offset
                window.scrollBy({ top: match.getBoundingClientRect().top - offset, behavior: 'instant' })
                match.focus({ preventScroll: true })
            }
            saved = null
        }
    }
    function scroll() {
        if (saved || clicked) return
        clearTimeout(timer)
        timer = setTimeout(remember, 160)
    }
    function hide() {
        if (!clicked) remember()
    }
    function show(event) {
        // A frozen back/forward page may still contain a work that became private.
        if (event.persisted) location.reload()
    }
    onMounted(() => {
        if (saved) {
            for (const event of ['wheel', 'touchmove', 'pointerdown', 'keydown', 'focusin']) {
                window.addEventListener(event, cancel, { capture: true, passive: true, signal: intent.signal })
            }
        }
        window.addEventListener('scroll', scroll, { passive: true })
        window.addEventListener('pagehide', hide)
        window.addEventListener('pageshow', show)
    })
    onBeforeUnmount(() => {
        disposed = true
        intent.abort()
        clearTimeout(timer)
        cancelAnimationFrame(frame)
        window.removeEventListener('scroll', scroll)
        window.removeEventListener('pagehide', hide)
        window.removeEventListener('pageshow', show)
    })
    return { targetPage, remember, restore, progress: page => { loadedPage = page }, refreshFirstPage: !!saved && navigation === 'back_forward' }
}
