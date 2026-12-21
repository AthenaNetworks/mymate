import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { AlertConditionType, AlertTemplate, AlertTemplateContent, MessageFormat } from '../../../types';

const templatesKey = ['alert-templates'] as const;
const messageSettingsKey = ['settings', 'alert-messages'] as const;

export interface AlertTemplateList {
    data: AlertTemplate[];
    /** The read-only template formatted transports use until they pick one. */
    builtin: { name: string; content: AlertTemplateContent };
}

export function useAlertTemplates() {
    return useQuery({
        queryKey: templatesKey,
        queryFn: async (): Promise<AlertTemplateList> => (await apiClient.get<AlertTemplateList>('/alert-templates')).data,
    });
}

export interface AlertTemplateInput {
    id?: number;
    name: string;
    description?: string | null;
    content: AlertTemplateContent;
}

export function useSaveAlertTemplate() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, ...input }: AlertTemplateInput): Promise<AlertTemplate> => {
            const { data } = id
                ? await apiClient.put<{ data: AlertTemplate }>(`/alert-templates/${id}`, input)
                : await apiClient.post<{ data: AlertTemplate }>('/alert-templates', input);
            return data.data;
        },
        onSuccess: () => qc.invalidateQueries({ queryKey: templatesKey }),
    });
}

export function useDeleteAlertTemplate() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (id: number): Promise<void> => {
            await apiClient.delete(`/alert-templates/${id}`);
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: templatesKey });
            qc.invalidateQueries({ queryKey: ['alert-transports'] }); // they fall back to the built-in one
        },
    });
}

export interface TemplatePreviewInput {
    content: AlertTemplateContent | null;
    condition: AlertConditionType;
    recovery: boolean;
    format: MessageFormat;
    /** Whose card or summary to show (Teams' if left out). */
    transport?: 'teams' | 'discord';
    device_id: number | null;
}

export interface TemplatePreview {
    subject: string;
    text: string;
    html: string | null;
    short: string;
    short_length: number;
    version: string;
    fallback: boolean;
    /** Teams formats: the size of the message as sent (Teams takes 28 KB). */
    bytes: number | null;
    /** Discord formats: the characters it counts (it takes 6,000). */
    characters: number | null;
    /** Whether this server can draw graphs (it has resvg); otherwise emails link to them. */
    graphs_available: boolean;
    /** Liquid syntax errors by field path (versions.general.alert.body): these block saving. */
    errors: Record<string, string>;
    /** Unknown variables or filters, by field path. */
    warnings: Record<string, string>;
}

/** The rendered message for the editor's preview; re-run as the input changes (debounced by the caller). */
export function useTemplatePreview(input: TemplatePreviewInput | null) {
    return useQuery({
        queryKey: ['alert-templates', 'preview', input],
        enabled: input !== null,
        placeholderData: (prev) => prev,
        queryFn: async (): Promise<TemplatePreview> =>
            (await apiClient.post<{ data: TemplatePreview }>('/alert-templates/preview', input)).data.data,
    });
}

export function useAlertMessageSettings() {
    return useQuery({
        queryKey: messageSettingsKey,
        queryFn: async (): Promise<{ timezone: string }> =>
            (await apiClient.get<{ data: { timezone: string } }>('/settings/alert-messages')).data.data,
    });
}

export function useSaveAlertMessageSettings() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (input: { timezone: string }) =>
            (await apiClient.put<{ data: { timezone: string } }>('/settings/alert-messages', input)).data.data,
        onSuccess: (data) => {
            qc.setQueryData(messageSettingsKey, data);
            qc.invalidateQueries({ queryKey: ['alert-templates', 'preview'] });
        },
    });
}
