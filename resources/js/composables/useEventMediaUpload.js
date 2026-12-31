import { router } from '@inertiajs/vue3';
import { useToast } from 'primevue/usetoast';
import { useS3Upload } from '@/composables/useS3Upload';

const ALLOWED = [
    'image/jpeg', 'image/png', 'image/webp', 'image/gif',
    'video/mp4', 'video/quicktime', 'video/webm', 'video/x-matroska',
];

/**
 * Photo and video uploads into an event. The routes come from the server, so
 * the band's page and the shared link use the same code against endpoints
 * scoped to the user or to the event's token.
 *
 * @param {Record<string, string>|null} routes  event.media_upload_routes
 * @param {object} extra  sent when saving; the band's endpoint needs `event_id`
 */
export function useEventMediaUpload(routes, extra = {}) {
    const toast = useToast();

    const { uploads, addFiles } = useS3Upload({
        routes: routes ?? {},
        initBody: (file) => ({ filename: file.name, size: file.size, content_type: file.type }),
        validate: (file) => ALLOWED.includes(file.type) ? null : 'unsupported file type',
        finalize: (file, key) => new Promise((resolve, reject) => {
            router.post(routes.store, { s3_key: key, original_name: file.name, mime: file.type, size: file.size, ...extra }, {
                preserveScroll: true, preserveState: true, onSuccess: resolve, onError: reject,
            });
        }),
        onUploaded: (file) => toast.add({ severity: 'success', summary: 'Uploaded', detail: file.name, life: 3000 }),
        onError: (file, message) => toast.add({ severity: 'error', summary: 'Upload failed', detail: `${file?.name}: ${message}`, life: 5000 }),
    });

    /** For a file input's change event. */
    const onPicked = (event) => {
        const files = Array.from(event.target.files || []);
        event.target.value = '';
        addFiles(files);
    };

    return { uploads, addFiles, onPicked };
}
