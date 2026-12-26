<template>
  <LoginView v-if="currentView === 'login' || !isAuthenticated" />
  <AppLayout v-else>
    <UsersView v-if="visibleView === 'users'" />
    <DeveloperView v-else-if="visibleView === 'developer'" />
    <DesignSystemView v-else-if="visibleView === 'design-system'" />
    <ChangelogView v-else-if="visibleView === 'changelog'" />
    <IntegrationsView v-else-if="visibleView === 'integrations'" />
    <SettingsView v-else-if="visibleView === 'settings'" />
    <TasksView v-else-if="visibleView === 'tasks'" />
    <OperationsView v-else-if="visibleView === 'operations'" />
    <SuppliesView v-else-if="visibleView === 'supplies'" />
    <PeopleView v-else />
  </AppLayout>
</template>

<script setup lang="ts">
import { computed, onMounted } from 'vue';
import AppLayout from './components/layout/AppLayout.vue';
import PeopleView from './views/PeopleView.vue';
import SuppliesView from './views/SuppliesView.vue';
import UsersView from './views/UsersView.vue';
import LoginView from './views/LoginView.vue';
import DeveloperView from './views/DeveloperView.vue';
import DesignSystemView from './views/DesignSystemView.vue';
import ChangelogView from './views/ChangelogView.vue';
import IntegrationsView from './views/IntegrationsView.vue';
import SettingsView from './views/SettingsView.vue';
import TasksView from './views/TasksView.vue';
import OperationsView from './views/OperationsView.vue';
import { useNavigation, type ActiveView } from './composables/useNavigation';
import { useAuth } from './composables/useAuth';

const { currentView } = useNavigation();
const { fetchCurrentUser, isAuthenticated, isAdmin, hasPermission } = useAuth();

// Telas restritas; as demais exigem apenas sessão
const viewAccess: Partial<Record<ActiveView, () => boolean>> = {
  people: () => hasPermission('people.view'),
  supplies: () => hasPermission('supplies.view'),
  tasks: () => hasPermission('operations.view'),
  operations: () => hasPermission('operations.view'),
  changelog: () => hasPermission('changelog.view'),
  integrations: () => hasPermission('integrations.view'),
  users: () => isAdmin.value,
  developer: () => isAdmin.value,
};
const canView = (view: ActiveView) => viewAccess[view]?.() ?? true;
const visibleView = computed<ActiveView>(() => {
  if (canView(currentView.value)) return currentView.value;
  return (['people', 'tasks', 'settings'] as ActiveView[]).find(canView)!;
});

onMounted(() => {
  fetchCurrentUser();
});
</script>
