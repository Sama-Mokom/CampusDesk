<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NotificationBell from './components/NotificationBell.vue'
import ThemeToggle from './components/ThemeToggle.vue'
import AppIcon from './components/ui/AppIcon.vue'
import { useAuth } from './composables/useAuth'
import { useRealtime } from './composables/useRealtime'
import { logout } from './services/auth'

const route = useRoute()
const router = useRouter()
const { user, isAuthenticated, clearAuth, refreshUser } = useAuth()
const { syncUser } = useRealtime()

watch(
  () => user.value,
  (currentUser) => {
    syncUser(currentUser)
  },
  { immediate: true }
)

onMounted(() => {
  if (localStorage.getItem('token')) {
    void refreshUser()
  }
})

const SIDEBAR_STORAGE_KEY = 'campusdesk_sidebar_collapsed'
const isCollapsed = ref(false)
try {
  isCollapsed.value = localStorage.getItem(SIDEBAR_STORAGE_KEY) === 'true'
} catch {
  // localStorage disabled or not available
}

function toggleSidebar() {
  isCollapsed.value = !isCollapsed.value
  try {
    localStorage.setItem(SIDEBAR_STORAGE_KEY, String(isCollapsed.value))
  } catch {
    // Ignore storage errors
  }
}

const mobileOpen = ref(false)
const loggingOut = ref(false)
const isAuthPage = computed(
  () => route.name === 'login' || route.name === 'register'
)
const roleLabel = computed(() => {
  if (user.value?.role === 'student') return 'Student portal'
  const level = user.value?.staff_profile?.admin_level
  return level === 'super_admin'
    ? 'System administration'
    : level === 'dept_admin'
      ? 'Department administration'
      : 'Staff workspace'
})
const initials = computed(
  () =>
    user.value?.name
      ?.split(/\s+/)
      .slice(0, 2)
      .map((part) => part[0])
      .join('')
      .toUpperCase() || 'CD'
)
const home = computed(() =>
  user.value?.role === 'student'
    ? '/student'
    : user.value?.staff_profile?.admin_level === 'super_admin'
      ? '/admin'
      : user.value?.staff_profile?.admin_level === 'dept_admin'
        ? '/dept-admin'
        : '/staff'
)
const navigation = computed(() => {
  const items: {
    label: string
    href: string
    icon: 'home' | 'requests' | 'plus' | 'users' | 'building'
  }[] = [{ label: 'Overview', href: home.value, icon: 'home' }]
  if (user.value?.role === 'student')
    items.push(
      {
        label: 'My requests',
        href: '/student/requests',
        icon: 'requests'
      },
      { label: 'New request', href: '/student/requests/new', icon: 'plus' }
    )
  else if (home.value === '/staff')
    items.push(
      { label: 'Unclaimed queue', href: '/staff/queue', icon: 'requests' },
      { label: 'My active cases', href: '/staff/cases', icon: 'users' },
      { label: 'Collection desk', href: '/staff/pickup', icon: 'building' }
    )
  else if (home.value === '/dept-admin')
    items.push(
      {
        label: 'Department requests',
        href: '/dept-admin/requests',
        icon: 'requests'
      },
      { label: 'Collection desk', href: '/dept-admin/pickup', icon: 'building' }
    )
  else if (home.value === '/admin')
    items.push(
      { label: 'Requests', href: '/admin/requests', icon: 'requests' },
      { label: 'Users', href: '/admin/users', icon: 'users' },
      { label: 'Faculties', href: '/admin/faculties', icon: 'building' },
      { label: 'Departments', href: '/admin/departments', icon: 'building' },
      { label: 'Programmes', href: '/admin/programmes', icon: 'building' },
      {
        label: 'Request types',
        href: '/admin/request-types',
        icon: 'requests'
      },
      { label: 'Status history', href: '/admin/history', icon: 'requests' }
    )
  return items
})
const activeHref = computed(
  () =>
    navigation.value
      .filter(
        (item) =>
          route.path === item.href ||
          (item.href !== home.value && route.path.startsWith(`${item.href}/`))
      )
      .sort((a, b) => b.href.length - a.href.length)[0]?.href
)
watch(
  () => route.path,
  async () => {
    mobileOpen.value = false
    await nextTick()
    document.getElementById('main-content')?.focus({ preventScroll: true })
  }
)
async function onLogout() {
  if (loggingOut.value) return
  loggingOut.value = true
  try {
    await logout()
  } finally {
    clearAuth()
    mobileOpen.value = false
    loggingOut.value = false
    await router.replace('/login')
  }
}
</script>

<template>
  <div class="min-h-screen bg-surface-page text-body">
    <a
      href="#main-content"
      class="skip-link"
      >Skip to main content</a
    >
    <aside
      v-if="!isAuthPage"
      class="fixed inset-y-0 left-0 z-30 hidden flex-col border-r border-inverse bg-inverse text-inverse-fg transition-[width] duration-200 ease-in-out lg:flex"
      :class="isCollapsed ? 'w-16' : 'w-60'"
    >
      <div
        class="flex h-20 items-center border-b border-inverse"
        :class="isCollapsed ? 'justify-center px-2' : 'justify-between px-4'"
      >
        <template v-if="!isCollapsed">
          <router-link
            :to="home"
            class="flex items-center gap-2.5 overflow-hidden"
          >
            <span
              class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-inverse-soft text-inverse-accent"
              ><AppIcon name="building"
            /></span>
            <span
              class="truncate text-xl font-bold tracking-tight"
              >CampusDesk<span class="text-inverse-accent">.</span></span
            >
          </router-link>
          <button
            type="button"
            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-inverse-muted transition-colors hover:bg-inverse-hover hover:text-inverse-fg"
            title="Collapse sidebar"
            aria-label="Collapse sidebar"
            @click="toggleSidebar"
          >
            <AppIcon name="chevron-left" />
          </button>
        </template>
        <button
          v-else
          type="button"
          class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-inverse-body transition-colors hover:bg-inverse-hover hover:text-inverse-fg"
          title="Expand sidebar"
          aria-label="Expand sidebar"
          @click="toggleSidebar"
        >
          <AppIcon name="menu" />
        </button>
      </div>
      <div
        v-if="!isCollapsed"
        class="px-6 pb-6 pt-4"
      >
        <p
          class="text-[10px] font-semibold uppercase tracking-[0.2em] text-inverse-muted"
        >
          Your workspace
        </p>
        <p class="mt-2 text-sm text-inverse-body">{{ roleLabel }}</p>
      </div>
      <nav
        aria-label="Main navigation"
        class="no-scrollbar min-h-0 flex-1 space-y-1.5 overflow-y-auto pb-4"
        :class="isCollapsed ? 'px-2' : 'px-3'"
      >
        <router-link
          v-for="item in navigation"
          :key="item.href"
          :to="item.href"
          :aria-current="activeHref === item.href ? 'page' : undefined"
          :title="isCollapsed ? item.label : undefined"
          class="flex min-h-11 items-center rounded-lg transition-colors"
          :class="[
            isCollapsed ? 'justify-center px-0' : 'gap-3 px-4 py-2.5 text-sm',
            activeHref === item.href
              ? 'bg-inverse-active font-semibold text-inverse-fg'
              : 'text-inverse-body hover:bg-inverse-hover hover:text-inverse-fg'
          ]"
        >
          <AppIcon :name="item.icon" /><span :class="{ 'sr-only': isCollapsed }">{{ item.label }}</span>
        </router-link>
      </nav>
      <div
        v-if="!isCollapsed"
        class="mx-5 mb-6 shrink-0 border-t border-inverse-divider pt-5"
      >
        <div class="flex items-start gap-3 text-inverse-muted">
          <AppIcon name="shield" />
          <p class="text-xs leading-relaxed">
            Your requests, documents, and progress. All in one place.
          </p>
        </div>
        <p class="mt-6 text-[11px] text-inverse-muted">
          CampusDesk · University services
        </p>
      </div>
    </aside>
    <div
      :class="[
        !isAuthPage ? (isCollapsed ? 'lg:pl-16' : 'lg:pl-60') : '',
        'transition-[padding-left] duration-200 ease-in-out'
      ]"
    >
      <header
        class="sticky top-0 z-20 border-b border-subtle bg-surface-card backdrop-blur"
      >
        <div
          class="mx-auto flex h-20 max-w-[1440px] items-center justify-between gap-3 px-4 sm:px-6 lg:px-8"
        >
          <div class="flex min-w-0 items-center gap-2">
            <button
              v-if="!isAuthPage"
              class="icon-button lg:hidden"
              type="button"
              :aria-expanded="mobileOpen"
              aria-controls="mobile-navigation"
              :aria-label="mobileOpen ? 'Close navigation' : 'Open navigation'"
              @click="mobileOpen = !mobileOpen"
            >
              <AppIcon :name="mobileOpen ? 'close' : 'menu'" />
            </button>
            <router-link
              :to="isAuthPage ? '/login' : home"
              class="flex items-center gap-2 font-bold text-heading"
              :class="isAuthPage ? 'text-xl' : 'text-lg lg:hidden'"
              ><AppIcon name="building" />CampusDesk<span class="text-accent-text"
                >.</span
              ></router-link
            >
            <div
              v-if="!isAuthPage"
              class="hidden lg:block"
            >
              <p class="text-sm font-semibold text-heading">
                {{ roleLabel }}
              </p>
              <p class="mt-0.5 text-xs text-muted">
                University request management
              </p>
            </div>
          </div>
          <div
            v-if="isAuthenticated && !isAuthPage"
            class="flex shrink-0 items-center gap-2 sm:gap-3"
          >
            <ThemeToggle />
            <NotificationBell />
            <div
              class="hidden items-center gap-3 border-l border-subtle pl-3 sm:flex"
            >
              <span
                class="flex h-9 w-9 items-center justify-center rounded-full bg-accent-soft text-xs font-bold text-accent-soft-text"
                >{{ initials }}</span
              ><span class="max-w-44 truncate text-sm font-semibold text-heading">{{
                user?.name
              }}</span>
            </div>
            <button
              type="button"
              class="icon-button"
              :disabled="loggingOut"
              :aria-label="loggingOut ? 'Logging out' : 'Log out'"
              title="Log out"
              @click="onLogout"
            >
              <AppIcon name="logout" />
            </button>
          </div>
          <div
            v-else
            class="flex shrink-0 items-center gap-3"
          >
            <span
              class="hidden text-xs text-muted sm:block"
              >University services, connected.</span
            >
            <ThemeToggle />
          </div>
        </div>
        <nav
          v-if="mobileOpen && !isAuthPage"
          id="mobile-navigation"
          aria-label="Mobile navigation"
          class="max-h-[calc(100dvh-5rem)] space-y-1 overflow-y-auto border-t border-subtle bg-surface-card p-4 lg:hidden"
          @keydown.esc="mobileOpen = false"
        >
          <div class="mb-3 flex items-center justify-between px-3">
            <p class="text-xs text-muted">
              {{ user?.name }} · {{ roleLabel }}
            </p>
            <ThemeToggle />
          </div>
          <router-link
            v-for="item in navigation"
            :key="item.href"
            :to="item.href"
            class="flex min-h-11 items-center gap-3 rounded-lg px-3 py-2 font-medium text-body hover:bg-surface-muted"
            :aria-current="activeHref === item.href ? 'page' : undefined"
            :class="{ 'bg-accent-soft text-accent-soft-text': activeHref === item.href }"
            @click="mobileOpen = false"
            ><AppIcon :name="item.icon" />{{ item.label }}</router-link
          >
        </nav>
      </header>
      <main
        id="main-content"
        tabindex="-1"
        :class="
          isAuthPage
            ? 'px-4 py-6 sm:p-8'
            : 'mx-auto max-w-[1440px] px-4 py-6 sm:px-6 lg:p-8'
        "
      >
        <router-view v-slot="{ Component }"
          ><transition
            name="fade"
            mode="out-in"
            ><component :is="Component" /></transition
        ></router-view>
      </main>
      <footer class="mx-auto max-w-[1440px] px-6 py-6 text-xs text-muted">
        <div
          class="flex flex-wrap justify-between gap-2 border-t border-subtle pt-5"
        >
          <span>CampusDesk · University request management</span
          ><span>Designed around your next step.</span>
        </div>
      </footer>
    </div>
  </div>
</template>
