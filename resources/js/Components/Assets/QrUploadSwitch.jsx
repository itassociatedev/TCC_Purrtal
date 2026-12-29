import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';

/** Turns photo upload on the QR page on or off for everyone. Only the IT Supervisor and the IT Admin see it. */
export default function QrUploadSwitch({ on, className = '' }) {
    const { auth, errors } = usePage().props;
    const [saving, setSaving] = useState(false);
    if (!auth?.user?.asset_access?.canSwitchQrUpload) return null;

    return (
        <div className={className}>
            <label className="flex min-h-[2.75rem] cursor-pointer items-center justify-between gap-4 text-sm">
                <span>
                    <span className="block font-bold text-gray-900">Photo upload on the QR page: {on ? 'On' : 'Off'}</span>
                    <span className="block text-gray-500">For everyone who may submit asset photos.</span>
                </span>
                <input
                    type="checkbox"
                    role="switch"
                    checked={on}
                    disabled={saving}
                    onChange={event => router.put(route('admin.assets.settings.qr-upload'), { on: event.target.checked }, {
                        preserveScroll: true,
                        preserveState: true,
                        onStart: () => setSaving(true),
                        onFinish: () => setSaving(false),
                    })}
                    className="peer sr-only"
                />
                <span aria-hidden="true" className="relative h-7 w-12 shrink-0 rounded-full bg-gray-400 transition-colors after:absolute after:left-1 after:top-1 after:h-5 after:w-5 after:rounded-full after:bg-white after:transition-transform peer-checked:bg-indigo-600 peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-500 peer-focus-visible:ring-offset-2 peer-disabled:opacity-50" />
            </label>
            {errors?.on && <p role="alert" className="mt-1 text-sm font-bold text-red-600">{errors.on}</p>}
        </div>
    );
}
