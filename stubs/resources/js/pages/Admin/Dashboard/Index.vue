<script setup lang="ts">
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import SkActivityList from '@lvntr/components/ui/widgets/SkActivityList.vue';
    import SkDonutChart from '@lvntr/components/ui/widgets/SkDonutChart.vue';
    import SkLineChart from '@lvntr/components/ui/widgets/SkLineChart.vue';
    import SkStatCard from '@lvntr/components/ui/widgets/SkStatCard.vue';
    import type {
        SkActivityItem,
        SkDonutSegment,
        SkLineSeries,
        SkTrend,
        SkWidgetColor,
    } from '@lvntr/components/ui/widgets/widgets';
    import { Head, usePage } from '@inertiajs/vue3';

    interface Props {
        welcomeMessage?: string | null;
    }

    withDefaults(defineProps<Props>(), {
        welcomeMessage: null,
    });

    const page = usePage();
    const user = computed(() => page.props.auth?.user);

    const dateFormatOptions: Intl.DateTimeFormatOptions = {
        weekday: 'long',
        year: 'numeric',
        month: 'long',
        day: 'numeric',
    };
    const currentDate = ref('');

    onMounted(() => {
        currentDate.value = new Date().toLocaleDateString(document.documentElement.lang || 'en-US', dateFormatOptions);
    });

    interface Kpi {
        label: string;
        value: string;
        delta: string;
        trend: SkTrend;
        icon: string;
        color: SkWidgetColor;
        spark: number[];
    }

    const kpis: Kpi[] = [
        {
            label: 'Total Revenue',
            value: '$284,650',
            delta: '+12.4%',
            trend: 'up',
            icon: 'pi pi-wallet',
            color: 'emerald',
            spark: [22, 28, 26, 32, 30, 38, 44, 42, 48, 52, 50, 58],
        },
        {
            label: 'Active Users',
            value: '3,842',
            delta: '+8.1%',
            trend: 'up',
            icon: 'pi pi-users',
            color: 'sky',
            spark: [40, 42, 48, 45, 52, 55, 58, 62, 60, 68, 72, 78],
        },
        {
            label: 'New Orders',
            value: '186',
            delta: '-3.2%',
            trend: 'down',
            icon: 'pi pi-shopping-cart',
            color: 'amber',
            spark: [60, 58, 62, 55, 50, 52, 48, 52, 46, 42, 40, 44],
        },
        {
            label: 'Conversion Rate',
            value: '4.68%',
            delta: '+1.9%',
            trend: 'up',
            icon: 'pi pi-chart-line',
            color: 'violet',
            spark: [30, 32, 28, 34, 36, 40, 38, 44, 48, 46, 50, 54],
        },
    ];

    const revenueMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const revenueSeries: SkLineSeries[] = [
        { label: 'This year', values: [38, 52, 45, 62, 58, 72, 68, 84, 78, 92, 88, 104] },
        { label: 'Last year', values: [28, 36, 42, 48, 44, 54, 58, 62, 66, 70, 74, 80], muted: true },
    ];

    const categories: SkDonutSegment[] = [
        { label: 'Software', value: 42 },
        { label: 'Hardware', value: 26 },
        { label: 'Service', value: 18 },
        { label: 'Consulting', value: 14 },
    ];

    const thousands = (value: number): string => `$${value}K`;

    interface Order {
        id: string;
        customer: string;
        email: string;
        product: string;
        amount: string;
        status: 'completed' | 'pending' | 'failed';
        date: string;
    }

    const recentOrders: Order[] = [
        {
            id: '#ORD-4821',
            customer: 'Alice Smith',
            email: 'alice@example.com',
            product: 'Pro Plan',
            amount: '$2,499',
            status: 'completed',
            date: '2 min ago',
        },
        {
            id: '#ORD-4820',
            customer: 'Michael Johnson',
            email: 'michael@example.com',
            product: 'Enterprise',
            amount: '$8,900',
            status: 'completed',
            date: '12 min ago',
        },
        {
            id: '#ORD-4819',
            customer: 'Sarah Williams',
            email: 'sarah@example.com',
            product: 'Starter',
            amount: '$499',
            status: 'pending',
            date: '38 min ago',
        },
        {
            id: '#ORD-4818',
            customer: 'David Brown',
            email: 'david@example.com',
            product: 'Pro Plan',
            amount: '$2,499',
            status: 'completed',
            date: '1 hr ago',
        },
        {
            id: '#ORD-4817',
            customer: 'Emma Davis',
            email: 'emma@example.com',
            product: 'Addon Pack',
            amount: '$349',
            status: 'failed',
            date: '2 hr ago',
        },
        {
            id: '#ORD-4816',
            customer: 'Chris Wilson',
            email: 'chris@example.com',
            product: 'Enterprise',
            amount: '$8,900',
            status: 'completed',
            date: '3 hr ago',
        },
    ];

    const statusMap: Record<Order['status'], { label: string; severity: 'success' | 'warn' | 'danger' }> = {
        completed: { label: 'Completed', severity: 'success' },
        pending: { label: 'Pending', severity: 'warn' },
        failed: { label: 'Failed', severity: 'danger' },
    };

    const activities: SkActivityItem[] = [
        {
            actor: 'Alice S.',
            text: 'placed a new order',
            target: '#ORD-4821',
            time: '2 min ago',
            icon: 'pi pi-shopping-bag',
            color: 'emerald',
        },
        {
            actor: 'Michael J.',
            text: 'made a payment of',
            target: '$8,900',
            time: '12 min ago',
            icon: 'pi pi-credit-card',
            color: 'sky',
        },
        {
            actor: 'Sarah W.',
            text: 'created an account',
            time: '38 min ago',
            icon: 'pi pi-user-plus',
            color: 'violet',
        },
        {
            actor: 'David B.',
            text: 'upgraded plan',
            target: 'Pro → Enterprise',
            time: '1 hr ago',
            icon: 'pi pi-arrow-circle-up',
            color: 'amber',
        },
        {
            actor: 'Emma D.',
            text: 'contacted support',
            target: '#TCK-1204',
            time: '2 hr ago',
            icon: 'pi pi-comments',
            color: 'rose',
        },
    ];

    interface TopCustomer {
        name: string;
        email: string;
        total: string;
        orders: number;
        avatar: string;
    }

    const topCustomers: TopCustomer[] = [
        { name: 'Michael Johnson', email: 'michael@example.com', total: '$42,800', orders: 18, avatar: 'MJ' },
        { name: 'Alice Smith', email: 'alice@example.com', total: '$28,450', orders: 12, avatar: 'AS' },
        { name: 'Chris Wilson', email: 'chris@example.com', total: '$19,200', orders: 9, avatar: 'CW' },
        { name: 'David Brown', email: 'david@example.com', total: '$14,600', orders: 7, avatar: 'DB' },
    ];
</script>

<template>
  <Head title="Dashboard" />

  <AdminLayout>
    <div class="w-full space-y-6">
      <Message
        severity="info"
        :closable="false"
      >
        {{ $t('sk-common.demo_banner') }}
      </Message>

      <!-- Header -->
      <header class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 class="text-2xl font-bold tracking-tight text-surface-900 dark:text-surface-0">
            Welcome, {{ user?.first_name || 'Admin' }}
          </h1>
          <p class="mt-1 text-sm text-surface-500 dark:text-surface-400">
            <template v-if="currentDate">
              {{ currentDate }} —
            </template>here's today's summary.
          </p>
        </div>
      </header>

      <!-- Welcome Message (from Settings > General) -->
      <section
        v-if="welcomeMessage"
        class="rounded-xl border border-surface-200 bg-surface-0 p-5 dark:border-surface-700 dark:bg-surface-900"
      >
        <div
          class="sk-prose"
          v-html="welcomeMessage"
        />
      </section>

      <!-- KPI Grid -->
      <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <SkStatCard
          v-for="kpi in kpis"
          :key="kpi.label"
          v-bind="kpi"
        />
      </section>

      <!-- Revenue + Category -->
      <section class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <SkCard
          class="lg:col-span-2"
          :host-page-header="false"
        >
          <template #title>
            <h2>Revenue Trend</h2>
          </template>
          <template #subtitle>
            Last 12 months — compared to previous year
          </template>

          <SkLineChart
            label="Revenue Trend"
            :labels="revenueMonths"
            :series="revenueSeries"
            :format="thousands"
          />
        </SkCard>

        <SkCard :host-page-header="false">
          <template #title>
            <h2>Category Distribution</h2>
          </template>
          <template #subtitle>
            This quarter
          </template>

          <SkDonutChart
            :segments="categories"
            total-label="Total"
            :format="thousands"
          />
        </SkCard>
      </section>

      <!-- Orders + Activity -->
      <section class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <SkCard
          class="lg:col-span-2"
          :host-page-header="false"
          flush
        >
          <template #title>
            <h2>Recent Orders</h2>
          </template>
          <template #subtitle>
            Last 24 hours
          </template>

          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="bg-surface-50 dark:bg-surface-800/50">
                <tr
                  class="text-left text-xs uppercase tracking-wider text-surface-500 dark:text-surface-400"
                >
                  <th class="px-6 py-3 font-medium">
                    Order
                  </th>
                  <th class="px-6 py-3 font-medium">
                    Customer
                  </th>
                  <th class="px-6 py-3 font-medium">
                    Product
                  </th>
                  <th class="px-6 py-3 font-medium">
                    Amount
                  </th>
                  <th class="px-6 py-3 font-medium">
                    Status
                  </th>
                </tr>
              </thead>
              <tbody class="divide-y divide-surface-200 dark:divide-surface-700">
                <tr
                  v-for="order in recentOrders"
                  :key="order.id"
                  class="hover:bg-surface-50 dark:hover:bg-surface-800/30"
                >
                  <td class="px-6 py-3 font-mono text-xs text-surface-600 dark:text-surface-400">
                    {{ order.id }}
                  </td>
                  <td class="px-6 py-3">
                    <div class="font-medium text-surface-900 dark:text-surface-0">
                      {{ order.customer }}
                    </div>
                    <div class="text-xs text-surface-500 dark:text-surface-400">
                      {{ order.date }}
                    </div>
                  </td>
                  <td class="px-6 py-3 text-surface-700 dark:text-surface-300">
                    {{ order.product }}
                  </td>
                  <td class="px-6 py-3 font-semibold text-surface-900 dark:text-surface-0">
                    {{ order.amount }}
                  </td>
                  <td class="px-6 py-3">
                    <Tag
                      :value="statusMap[order.status].label"
                      :severity="statusMap[order.status].severity"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </SkCard>

        <SkCard :host-page-header="false">
          <template #title>
            <h2>Activity Feed</h2>
          </template>
          <template #subtitle>
            Live updates
          </template>

          <SkActivityList :items="activities" />
        </SkCard>
      </section>

      <!-- Top Customers -->
      <SkCard :host-page-header="false">
        <template #title>
          <h2>Top Customers</h2>
        </template>
        <template #subtitle>
          Highest spenders
        </template>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div
            v-for="(c, i) in topCustomers"
            :key="c.email"
            class="flex items-center gap-3 rounded-lg border border-surface-200 p-4 transition hover:border-primary-400 dark:border-surface-700 dark:hover:border-primary-500"
          >
            <div class="relative">
              <div
                class="flex h-11 w-11 items-center justify-center rounded-full bg-linear-to-br from-primary-500 to-violet-500 text-sm font-semibold text-white"
              >
                {{ c.avatar }}
              </div>
              <span
                class="absolute -right-1 -top-1 flex h-5 w-5 items-center justify-center rounded-full bg-amber-400 text-xs font-bold text-white ring-2 ring-surface-0 dark:ring-surface-900"
              >
                {{ i + 1 }}
              </span>
            </div>
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-surface-900 dark:text-surface-0">
                {{ c.name }}
              </p>
              <p class="truncate text-xs text-surface-500 dark:text-surface-400">
                {{ c.orders }} orders · {{ c.total }}
              </p>
            </div>
          </div>
        </div>
      </SkCard>
    </div>
  </AdminLayout>
</template>
