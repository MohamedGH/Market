export type VendorProfile = {
  id: number;
  business_name: string;
  slug: string;
  business_type: string | null;
  city: string | null;
  postal_code: string | null;
  status: string;
};

export type AuthUser = {
  id: number;
  name: string;
  email: string;
  phone?: string | null;
};

export type AuthSession = {
  token: string;
  user: AuthUser;
  vendors: VendorProfile[];
};

export type AuthMeResponse = {
  user: AuthUser;
  vendors: VendorProfile[];
};