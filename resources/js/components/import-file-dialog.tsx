import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { ReactNode, useState } from 'react';

interface ImportFileDialogProps {
    open: boolean;
    onClose: () => void;
    title: string;
    description: ReactNode;
    /** Where the filled-in file is posted (field name "file") */
    importUrl: string;
    templateUrl: string;
}

/**
 * Upload a CSV/Excel file to an import route, with a link to its template.
 * The server answers with a flash message (success, or a warning listing
 * the skipped rows), shown by the layout.
 */
export function ImportFileDialog({ open, onClose, title, description, importUrl, templateUrl }: ImportFileDialogProps) {
    const [file, setFile] = useState<File | null>(null);
    const [processing, setProcessing] = useState(false);

    const close = () => {
        setFile(null);
        onClose();
    };

    const submit = () => {
        if (!file) {
            return;
        }

        const formData = new FormData();
        formData.append('file', file);

        router.post(importUrl, formData, {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: close,
        });
    };

    return (
        <Dialog open={open} onOpenChange={(isOpen) => !isOpen && !processing && close()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>

                <a href={templateUrl} className="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline" download>
                    <Download className="h-4 w-4" />
                    Download template
                </a>

                <div>
                    <label htmlFor="import_file" className="mb-1 block text-sm font-medium">
                        File
                    </label>
                    <input
                        id="import_file"
                        name="file"
                        type="file"
                        accept=".csv,.txt,.xlsx,.xls"
                        className="block w-full rounded-md border border-input text-sm file:mr-2 file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-secondary-foreground hover:file:bg-secondary/80"
                        onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                    />
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={close} disabled={processing}>
                        Cancel
                    </Button>
                    <Button type="button" onClick={submit} disabled={!file || processing}>
                        {processing ? 'Importing…' : 'Import'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
