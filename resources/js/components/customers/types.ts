export type RowAction = 'pay' | 'promise' | 'block' | 'unblock' | 'pause' | 'resume' | 'sync' | 'recharge' | 'package' | 'ticket' | 'status';

export interface CustomerLine {
    id: number;
    pppoe_username: string | null;
    package: string;
    package_id: number;
    status: string;
    service_level: string;
    expires_on: string | null;
    billing_type: string;
    blocked: boolean;
    promise_until: string | null;
}

export interface CustomerRow {
    id: number;
    code: string;
    name: string;
    phone: string;
    phone_masked: boolean;
    area: string | null;
    status: string;
    joined_at: string | null;
    connection: CustomerLine | null;
    connections: number;
    owed_minor: number;
    wallet_minor: number;
}
