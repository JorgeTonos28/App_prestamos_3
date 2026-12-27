import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

export function useCommercialAccess() {
    const page = usePage();
    return computed(() => !page.props.commercialEnabled
        || ['active', 'canceling', 'manual'].includes(page.props.commercialAccess));
}
