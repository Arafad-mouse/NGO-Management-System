import { useAuth, useOrganization } from "@clerk/react";
import { useEffect, useRef } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { api, clearAuthToken, setClerkTokenProvider } from "@/lib/api";
import { syncAllDataFromBackend, useAuthStore } from "@/store";

export const ClerkSessionBridge: React.FC = () => {
  const { getToken, isLoaded, isSignedIn, orgId, orgRole } = useAuth();
  const { organization } = useOrganization();
  const navigate = useNavigate();
  const location = useLocation();
  // pathname is read once after bootstrap for the post-login redirect — keep it
  // out of the effect deps so navigation doesn't retrigger the session gate
  const pathnameRef = useRef(location.pathname);
  pathnameRef.current = location.pathname;
  const bootstrappedRef = useRef<string | null>(null);
  const pendingKeyRef = useRef<string | null>(null);
  const gateClearedRef = useRef(false);
  // Clerk values that can churn identity/value between renders — refs so they
  // can't retrigger the bootstrap effect (and the session gate)
  const getTokenRef = useRef(getToken);
  getTokenRef.current = getToken;
  const orgRoleRef = useRef(orgRole);
  orgRoleRef.current = orgRole;
  const orgNameRef = useRef(organization?.name);
  orgNameRef.current = organization?.name;

  // bootstrap can stall on a hanging Clerk token or API call — fire once on mount so
  // dep churn can't re-arm it; once cleared, bootstrap never re-raises the gate
  useEffect(() => {
    const watchdog = window.setTimeout(() => {
      if (useAuthStore.getState().isInitializing) {
        useAuthStore.setState({ isInitializing: false });
      }
      gateClearedRef.current = true;
    }, 10000);
    return () => window.clearTimeout(watchdog);
  }, []);

  useEffect(() => {
    if (!isLoaded) {
      useAuthStore.setState({ isInitializing: true });
      return;
    }

    setClerkTokenProvider(isSignedIn ? getTokenRef.current : null);
    if (!isSignedIn) {
      bootstrappedRef.current = null;
      if (!useAuthStore.getState().token) {
        useAuthStore.setState({ user: null, isAuthenticated: false });
      }
      useAuthStore.setState({ isInitializing: false });
      return;
    }

    clearAuthToken();
    if (!orgId) {
      useAuthStore.setState({ user: null, token: null, isAuthenticated: false, isInitializing: false });
      navigate("/onboarding/organization", { replace: true });
      return;
    }

    // already bootstrapped for this org session — don't flash the gate again
    const sessionKey = `${orgId}:${orgRoleRef.current}`;
    if (bootstrappedRef.current === sessionKey && useAuthStore.getState().isAuthenticated) {
      useAuthStore.setState({ isInitializing: false });
      return;
    }

    // a bootstrap for this org is already in flight — it owns the gate
    if (pendingKeyRef.current === orgId) {
      return;
    }
    pendingKeyRef.current = orgId;

    let cancelled = false;
    if (!gateClearedRef.current) {
      useAuthStore.setState({ isInitializing: true });
    }
    void (async () => {
      try {
        if (orgRoleRef.current === "org:admin") {
          // best-effort org sync — a failure here must not take down session bootstrap
          await api.organizations.synchronize(orgNameRef.current || "Easy MFI organization").catch(() => null);
        }

        const response = await api.auth.me();
        const user = response.data;
        if (cancelled) return;

        if (!response.success || !user) {
          useAuthStore.setState({ user: null, isAuthenticated: false, isInitializing: false });
          return;
        }

        useAuthStore.setState({
          user: {
            id: String(user.id),
            name: user.name,
            email: user.email || "",
            phone: user.phone || "",
            role: user.role,
            branchId: user.branchId ? String(user.branchId) : undefined,
            customerId: user.customerId || undefined,
            staffCode: user.staffCode || undefined,
          },
          token: null,
          isAuthenticated: true,
          isLive: true,
          backendOnline: true,
          isInitializing: false,
        });
        bootstrappedRef.current = `${orgId}:${orgRoleRef.current}`;
        void syncAllDataFromBackend();
        if (pathnameRef.current === "/login" || pathnameRef.current === "/") {
          navigate("/");
        }
      } catch {
        if (!cancelled) {
          useAuthStore.setState({ user: null, isAuthenticated: false, isInitializing: false, backendOnline: false });
        }
      } finally {
        if (pendingKeyRef.current === orgId) {
          pendingKeyRef.current = null;
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [isLoaded, isSignedIn, navigate, orgId]);

  return null;
};
