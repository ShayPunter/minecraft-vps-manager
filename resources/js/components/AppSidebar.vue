<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Bell,
    FolderGit2,
    Globe,
    HardDrive,
    LayoutGrid,
    Server,
    Users,
} from '@lucide/vue';
import { computed, onUnmounted } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { edit as adminAlerts } from '@/routes/admin/alerts';
import { edit as adminDns } from '@/routes/admin/dns';
import { index as adminServers } from '@/routes/admin/servers';
import { index as adminUsers } from '@/routes/admin/users';
import { edit as adminWorldStorage } from '@/routes/admin/world-storage';
import type { NavItem } from '@/types';

const page = usePage();

// On a phone the menu lies on top of the page, so it closes once a page is picked (#6738).
// `navigate` misses a visit to the page you are on, and `finish` a prefetched one. Status
// polls are async visits: they leave an open menu alone.
const { setOpenMobile } = useSidebar();
const stopListening = [
    router.on('navigate', () => setOpenMobile(false)),
    router.on('finish', (event) => {
        if (!event.detail.visit.async) {
            setOpenMobile(false);
        }
    }),
];
onUnmounted(() => stopListening.forEach((stop) => stop()));

const isAdmin = computed(() => page.props.auth.isAdmin);

const mainNavItems: NavItem[] = [
    { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
];

// Pages say "Admin → DNS": this is that Admin (#6761).
const adminNavItems: NavItem[] = [
    { title: 'Servers', href: adminServers(), icon: Server },
    { title: 'Users', href: adminUsers(), icon: Users },
    { title: 'World storage', href: adminWorldStorage(), icon: HardDrive },
    { title: 'DNS', href: adminDns(), icon: Globe },
    { title: 'Alerts', href: adminAlerts(), icon: Bell },
];

const repositoryUrl = 'https://github.com/ShayPunter/minecraft-vps-manager';

const footerNavItems: NavItem[] = [
    {
        title: 'Repository',
        href: repositoryUrl,
        icon: FolderGit2,
    },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <nav aria-label="Main" class="flex flex-col gap-2">
                <NavMain :items="mainNavItems" />
                <NavMain v-if="isAdmin" label="Admin" :items="adminNavItems" />
            </nav>
        </SidebarContent>

        <SidebarFooter>
            <NavFooter v-if="isAdmin" :items="footerNavItems" />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
