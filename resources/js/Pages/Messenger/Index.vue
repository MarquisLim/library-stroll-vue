<template>
    <AppLayout ref="layout" title="Чат">
        <div class="fixed inset-x-0 top-16 bottom-0 z-0 flex overflow-hidden bg-base-100">

            <!-- Sidebar -->
            <aside
                :class="[
          'bg-base-100 border-r border-base-300 overflow-y-auto transition-transform pt-safe-t',
          'w-100',
          'fixed inset-y-0 left-0 z-20 transform',
          showSidebar ? 'translate-x-0' : '-translate-x-full',
          'sm:static sm:translate-x-0',
          'sm:h-full'
        ]"
            >
                <div class="p-4 border-b border-base-300">
                    <button
                        @click="newChatModal.open()"
                        class="btn btn-outline btn-sm w-full flex items-center justify-center gap-2"
                    >
                        + <span>Новый чат</span>
                    </button>
                </div>
                <ConversationsSidebar
                    :items="conversations"
                    :active-id="conversation?.id"
                />
            </aside>

            <!-- Overlay для мобильной версии -->
            <div
                v-if="showSidebar"
                @click="showSidebar = false"
                class="fixed inset-0 bg-black/50 z-10 pt-safe-t sm:hidden"
            />

            <!-- Main area -->
            <div class="flex min-h-0 flex-1 flex-col">

                <!-- Header (скрыт, если conversation = null) -->
                <div class="flex shrink-0 items-center border border-base-300 bg-base-100/80 px-2 backdrop-blur-md">
                    <button
                        @click="showSidebar = !showSidebar"
                        class="sm:hidden p-2"
                    >
                        <ChevronLeftIcon class="w-6 h-6" />
                    </button>

                    <div class="flex items-center border-base-300 h-16 w-full relative px-2">

                        <!-- Сам заголовок -->
                        <ChatHeader
                            v-if="conversation"
                            :conversation="conversation"
                            :other-user="otherUser"
                        />

                        <!-- Правее заголовка — обёрнутый в relative дропдаун -->
                        <div v-if="conversation" class="relative">
                            <div class="dropdown">
                                <div
                                    tabindex="0"
                                    role="button"
                                    class="btn btn-ghost btn-circle p-2"
                                >
                                    <EllipsisHorizontalIcon class="w-6 h-6 text-base-content/70" />
                                </div>
                                <ul
                                    tabindex="0"
                                    class="dropdown-content menu bg-base-100 rounded-box z-50 w-48 p-2 shadow-sm border border-base-300"
                                >
                                    <!-- Если это диалог -->
                                    <template v-if="conversation.type === 'dialog'">
                                        <li v-if="otherUser">
                                            <Link
                                                :href="`/profile/${otherUser.id}`"
                                                class="flex items-center gap-2 px-4 py-2 hover:bg-base-200 text-sm"
                                            >
                                                Профиль
                                            </Link>
                                        </li>
                                        <li v-if="otherUser">
                                            <button
                                                @click="toggleBlock"
                                                class="flex items-center gap-2 px-4 py-2 hover:bg-base-200 text-sm"
                                                :class="isBlockedByMe
                                                ? 'text-green-600'
                                                : 'text-red-600'"
                                            >
                                                {{ isBlockedByMe ? 'Разблокировать' : 'Заблокировать' }}
                                            </button>

                                        </li>
                                        <li>
                                            <button
                                                @click="deleteChat"
                                                class="flex items-center gap-2 w-full text-left px-4 py-2 hover:bg-base-200 text-red-600 text-sm"
                                            >
                                                Удалить чат
                                            </button>
                                        </li>
                                    </template>

                                    <!-- Если это группа -->
                                    <template v-else>
                                        <li>
                                            <button
                                                @click="groupSettings.open()"
                                                class="flex items-center gap-2 w-full text-left px-4 py-2 hover:bg-base-200 text-sm"
                                            >
                                                Редактировать группу
                                            </button>
                                        </li>
                                        <li v-if="conversation.pivot?.role !== 'admin'">
                                            <button
                                                @click="leaveGroup"
                                                class="flex items-center gap-2 w-full text-left px-4 py-2 hover:bg-base-200 text-red-600 text-sm"
                                            >
                                                Выйти из группы
                                            </button>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </div>
                        <!-- /кнопка «три точки» -->

                    </div>
                </div>
                <!-- /Header -->
                <p v-if="actionError" class="p-3 text-sm text-error" role="alert">{{ actionError }}</p>

                <!-- Chat body or placeholder -->
                <div class="flex min-h-0 flex-1 flex-col overflow-hidden">
                    <MessagesList
                        v-if="conversation"
                        :key="conversation.id"
                        ref="messagesListRef"
                        :conversation-id="conversation.id"
                        :initial="initMsgs"
                        :last-read-id="conversation.pivot?.last_read_id"
                        @read="handleRead"
                        @reply="onReplyFromList"
                    />
                    <div
                        v-else
                        class="flex-1 flex flex-col items-center justify-center text-base-content/60 space-y-4"
                    >
                        <!-- Mobile button -->
                        <button
                            @click="showSidebar = true"
                            class="sm:hidden flex flex-col items-center px-6 py-4 border border-base-300 rounded-lg hover:bg-base-200 transition"
                        >
                            <img src="/niko.webp" alt="niko" class="w-24 h-24 mb-2" />
                            <span class="font-medium mb-1">Выберите чат слева</span>
                            <ChevronLeftIcon class="w-6 h-6" />
                        </button>

                        <!-- Desktop hint -->
                        <div class="hidden sm:flex flex-row items-center space-x-4">
                            <ChevronLeftIcon class="w-8 h-8 animate-pulse" />
                            <img src="/niko.webp" alt="niko" class="w-24 h-24" />
                            <span class="text-lg font-medium">Выберите чат слева</span>
                        </div>
                    </div>
                </div>

                <!-- Composer -->
                <div v-if="conversation">
                    <MessageComposer
                        v-if="conversation.type === 'dialog' ? !hasBlockedMe : true"
                        :conversation-id="conversation.id"
                        :reply-to="replyToObject"
                        @sent="onMessageSent"
                    />
                    <div
                        v-else-if="conversation.type === 'dialog' && hasBlockedMe"
                        class="text-sm text-center text-base-content/50 py-4"
                    >
                        Вы не можете отправлять сообщения, так как вас заблокировали
                    </div>
                </div>
                <div
                    v-else-if="hasBlockedMe"
                    class="text-sm text-center text-base-content/50 py-4"
                >
                    Вы не можете отправлять сообщения, так как вас заблокировали
                </div>
            </div>

            <!-- Модалки -->
            <NewChatModal
                ref="newChatModal"
                :recent-users="recentUsers"
            />
            <GroupSettingsModal
                v-if="conversation"
                ref="groupSettings"
                :conversation="conversation"
            />
        </div>
    </AppLayout>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, reactive } from 'vue'
import axios from 'axios'
import { usePage, Link, router } from '@inertiajs/vue3'
import { ChevronLeftIcon, EllipsisHorizontalIcon } from '@heroicons/vue/24/outline'
import AppLayout from '@/Layouts/AppLayout.vue'
import ConversationsSidebar from '@/Components/Messenger/ConversationsSidebar.vue'
import ChatHeader from '@/Components/Messenger/ChatHeader.vue'
import MessagesList from '@/Components/Messenger/MessagesList.vue'
import MessageComposer from '@/Components/Messenger/MessageComposer.vue'
import NewChatModal from '@/Components/Messenger/NewChatModal.vue'
import GroupSettingsModal from '@/Components/Messenger/GroupSettingsModal.vue'

const page = usePage()
const layout = ref(null)
const actionError = ref('')
const conversation = page.props.conversation
const initMsgs = page.props.messages || []
const newChatModal = ref(null)
const groupSettings = ref(null)
const messagesListRef = ref(null)
const showSidebar = ref(false)
const authId = page.props.auth.user.id

const otherUser = computed(() => {
    return conversation?.users?.find((u) => u.id !== authId) || null
})

const isBlockedByMe = computed(() =>
    otherUser.value?.is_blocked_by_me === true
)

const hasBlockedMe = computed(() =>
    otherUser.value?.has_blocked_me === true
)
function toggleBlock() {
    if (!otherUser.value) return
    const id = otherUser.value.id
    const action = isBlockedByMe.value ? 'unblock' : 'block'
    const confirmText = isBlockedByMe.value
        ? 'Разблокировать пользователя?'
        : 'Заблокировать пользователя?'
    if (!confirm(confirmText)) return

    axios.post(`/users/${id}/${action}`)
        .then(() => {
            otherUser.value.is_blocked_by_me = !isBlockedByMe.value
        })
}


function deleteChat() {
    if (!conversation) return
    if (!confirm('Удалить чат? Это действие необратимо.')) return
    axios
        .delete(`/messenger/conversations/${conversation.id}`)
        .then(() => {
            router.visit(route('messenger.index'), { method: 'get' })
        })
}

const conversations = reactive(
    page.props.conversations.data.map((item) => ({
        ...item,
        unread: item.unread || 0
    }))
)

function handleRead({ newLastReadId }) {
    const conv = conversations.find((item) => item.id === conversation.id)
    if (conv) {
        layout.value?.markMessagesRead(conv.unread)
        conv.unread = 0
    }
    if (conversation?.pivot) {
        conversation.pivot.last_read_id = newLastReadId
    }
}

const replyToObject = ref(null)
function onReplyFromList(message) {
    replyToObject.value = message
}
function clearReply() {
    replyToObject.value = null
}

function onMessageSent(msg) {
    if (msg) {
        messagesListRef.value?.appendMessage(msg)
        updatePreview(conversation.id, msg)
    }
    clearReply()
}

const recentUsers = computed(() => {
    const map = new Map()
    for (const conv of page.props.conversations.data) {
        if (conv.type !== 'dialog') continue
        for (const u of conv.users) {
            if (u.id === authId) continue
            if (!map.has(u.id)) {
                map.set(u.id, {
                    id: u.id,
                    name: u.name,
                    avatar: u.profile_photo_url
                })
            }
        }
    }
    return Array.from(map.values())
})

async function leaveGroup() {
    if (!window.confirm('Выйти из группы?')) return
    actionError.value = ''
    try {
        await axios.post(route('messenger.conversations.leave', conversation.id))
        router.visit(route('messenger.index'))
    } catch {
        actionError.value = 'Не удалось выйти из группы. Обновите чат и попробуйте ещё раз.'
    }
}

const listeners = new Map()
let userChannel
function updatePreview(id, message) {
    const index = conversations.findIndex(item => item.id === id)
    if (index < 0) return
    const conv = conversations[index]
    if (conv.last_message?.id >= message.id) return
    conv.last_message = message
    if (message.user_id !== authId) conv.unread++
    if (index > 0) conversations.unshift(...conversations.splice(index, 1))
}

function subscribe(id) {
    if (listeners.has(id)) return
    const channel = window.Echo.private(`conversation.${id}`)
    const listener = ({ message }) => {
        if (conversation?.id === id) messagesListRef.value?.appendMessage(message)
        updatePreview(id, message)
    }
    channel.listen('.MessageSent', listener)
    listeners.set(id, { channel, listener })
}

function onCreated({ conversation: conv }) {
    if (!conversations.some(item => item.id === conv.id)) {
        conversations.unshift({ ...conv, unread: 0, last_message: conv.last_message ?? null })
    }
    subscribe(conv.id)
}

onMounted(() => {
    if (!window.Echo) return
    conversations.forEach(item => subscribe(item.id))
    if (conversation) subscribe(conversation.id)
    userChannel = window.Echo.private(`user.${authId}`)
    userChannel.listen('.ConversationCreated', onCreated)
})

onUnmounted(() => {
    // AppLayout shares these channels. Remove only this page's callbacks.
    listeners.forEach(({ channel, listener }) => channel.stopListening('.MessageSent', listener))
    userChannel?.stopListening('.ConversationCreated', onCreated)
})
</script>
