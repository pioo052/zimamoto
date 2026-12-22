/** Error type used by both API clients. Carries field errors for forms. */
export class ApiError extends Error {
  status: number;
  errors: Record<string, string[]>;
  code: string | null;
  network: boolean;

  constructor(status: number, message: string, errors: Record<string, string[]> = {}, code: string | null = null, network = false) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.errors = errors;
    this.code = code;
    this.network = network;
  }

  fieldError(field: string): string | null {
    return this.errors[field]?.[0] ?? null;
  }
}

export function errorMessage(error: unknown, fallback = 'Something went wrong. Please try again.'): string {
  if (error instanceof ApiError) return error.message;
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

export function isNetworkError(error: unknown): boolean {
  return error instanceof ApiError && error.network;
}

/** Map { field: [messages] } to { field: firstMessage } for inline form errors. */
export function firstFieldErrors(errors: Record<string, string[]>): Record<string, string> {
  const out: Record<string, string> = {};
  for (const [field, messages] of Object.entries(errors)) {
    if (messages[0]) out[field] = messages[0];
  }
  return out;
}
