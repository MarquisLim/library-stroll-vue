import { onBeforeUnmount, onMounted } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

export function useListReturn() {
    const page = usePage()
    const key = () => ['list', page.props.auth.user.id, page.url].join(':')
    let frame
    onMounted(() => {
        const saved = router.restore(key())
        if (!saved) return
        frame = requestAnimationFrame(() => {
            frame = requestAnimationFrame(() => {
                const row = [...document.querySelectorAll('[data-row]')]
                    .find(el => el.dataset.row === saved.id && el.offsetWidth)
                if (!row) return
                row.focus({ preventScroll: true })
                window.scrollBy({ top: row.getBoundingClientRect().top - saved.offset, behavior: 'instant' })
            })
        })
    })
    onBeforeUnmount(() => cancelAnimationFrame(frame))

    return event => {
        const row = event.target.closest('a[data-row]')
        if (row && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            router.remember({ id: row.dataset.row, offset: row.getBoundingClientRect().top }, key())
        }
    }
}
