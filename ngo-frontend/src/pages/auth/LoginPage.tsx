import React, { useState, useEffect } from "react";
import { SignIn, SignUp } from "@clerk/react";
import { useAuthStore, useOrgStore } from "@/store";
import { Link, useNavigate } from "react-router-dom";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { toast } from "@/components/ui/toast-system";
import {
  ShieldCheck,
  Lock,
  Phone,
  ArrowRight,
  Landmark,
  PiggyBank,
  Sparkles,
  Server,
  CheckCircle2,
  AlertCircle,
} from "@/lib/icons";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";

const LOGIN_STORIES = [
  {
    image: "/Landing_image.jpg",
    alt: "Farmer reviewing his finances on a phone in a cultivated field",
    eyebrow: "Community",
    headline: "Request, approve\nand pay easily",
  },
  {
    image: "/Landing_image_02.jpg",
    alt: "Market vendor counting payments at her grain stall",
    eyebrow: "Entrepreneurs",
    headline: "Empowering women\nin business",
  },
];

const LoginStoryCarousel: React.FC = () => {
  const [activeSlide, setActiveSlide] = useState(0);
  const [isPaused, setIsPaused] = useState(false);
  const [hasFocus, setHasFocus] = useState(false);
  const [isHovered, setIsHovered] = useState(false);
  const prefersReducedMotion = useReducedMotion();
  const slide = LOGIN_STORIES[activeSlide];
  const shouldRotate = !isPaused && !hasFocus && !isHovered && !prefersReducedMotion;

  useEffect(() => {
    if (!shouldRotate) return;

    const interval = window.setInterval(() => {
      setActiveSlide((current) => (current + 1) % LOGIN_STORIES.length);
    }, 6500);

    return () => window.clearInterval(interval);
  }, [shouldRotate]);

  const selectSlide = (index: number) => {
    setActiveSlide((index + LOGIN_STORIES.length) % LOGIN_STORIES.length);
    setIsPaused(true);
  };

  return (
    <section
      aria-label="Easy MFI stories"
      aria-roledescription="carousel"
      className="relative isolate flex h-full min-h-[642px] flex-col overflow-hidden bg-brand-950 px-6 py-6 text-white sm:px-8 sm:py-8 lg:px-9"
      onFocusCapture={() => setHasFocus(true)}
      onBlurCapture={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget as Node | null)) {
          setHasFocus(false);
        }
      }}
      onMouseEnter={() => setIsHovered(true)}
      onMouseLeave={() => setIsHovered(false)}
    >
      <div
        aria-live="off"
        className="absolute inset-0 -z-20"
        role="group"
        aria-label={`Slide ${activeSlide + 1} of ${LOGIN_STORIES.length}`}
        aria-roledescription="slide"
      >
        <AnimatePresence initial={false}>
          <motion.img
            key={slide.image}
            src={slide.image}
            alt={slide.alt}
            initial={prefersReducedMotion ? false : { opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            transition={{ duration: prefersReducedMotion ? 0 : 0.8, ease: "easeOut" }}
            className="absolute inset-0 h-full w-full object-cover"
            fetchPriority={activeSlide === 0 ? "high" : "auto"}
            loading={activeSlide === 0 ? "eager" : "lazy"}
          />
        </AnimatePresence>
      </div>
      <div
        aria-hidden="true"
        className="absolute inset-x-0 bottom-0 -z-10 h-44 bg-gradient-to-t from-brand-950/85 to-transparent"
      />

      <div className="flex-1" />

      <motion.p
        key={slide.image}
        initial={prefersReducedMotion ? false : { opacity: 0, y: 8 }}
        animate={{ opacity: 1, y: 0 }}
        transition={{ duration: prefersReducedMotion ? 0 : 0.5, ease: "easeOut" }}
        className="whitespace-pre-line pb-4 text-center text-2xl font-extrabold tracking-tight drop-shadow-md sm:text-3xl"
      >
        {slide.headline}
      </motion.p>

      <div className="flex flex-wrap items-center justify-center gap-4">
        <div className="flex items-center gap-1" role="group" aria-label="Choose a story">
          {LOGIN_STORIES.map((story, index) => (
            <button
              key={story.eyebrow}
              type="button"
              onClick={() => selectSlide(index)}
              aria-label={`Show story ${index + 1}: ${story.eyebrow}`}
              aria-pressed={activeSlide === index}
              className="flex min-h-11 items-center justify-center rounded-full px-0.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent-300"
            >
              <span
                className={`h-0.5 w-10 rounded-full transition-all motion-reduce:transition-none ${
                  activeSlide === index ? "bg-accent-300" : "bg-white/30"
                }`}
              />
            </button>
          ))}
          <span className="ml-2 text-xs font-medium tabular-nums text-white/75">
            {String(activeSlide + 1).padStart(2, "0")} / {String(LOGIN_STORIES.length).padStart(2, "0")}
          </span>
        </div>

      </div>
    </section>
  );
};

const ClerkAuthLayout: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <main className="flex min-h-svh flex-col items-center justify-center bg-white p-4 dark:bg-slate-950 sm:p-6 md:p-10">
    <div className="w-full max-w-sm md:max-w-[1118px]">
      <div className="grid overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900 md:grid-cols-2">
        <div className="relative hidden md:block">
          <LoginStoryCarousel />
        </div>

        <section className="flex flex-col justify-center bg-[#F7F8F6] p-6 sm:p-8 md:p-10 dark:bg-slate-800/40">
          <div className="mb-7 flex items-center justify-center gap-3">
            <img src="/logo.svg" alt="" className="h-10 w-10 rounded-xl bg-white p-1.5" />
            <div>
              <p className="text-sm font-extrabold tracking-tight text-slate-900 dark:text-white">Easy MFI System</p>
              <p className="text-xs text-slate-500 dark:text-slate-400">Institutional workspace</p>
            </div>
          </div>

          <div className="flex w-full justify-center">
            {children}
          </div>

          <div className="mt-6 flex flex-col items-center justify-center gap-3 text-center">
            <p className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
              <ShieldCheck className="h-4 w-4 text-primary-700" aria-hidden="true" />
              Secure access for your institution
            </p>
            <Link
              to="/legacy-login"
              className="rounded-md text-xs font-semibold text-brand-700 underline decoration-brand-300 underline-offset-4 hover:text-brand-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-600 focus-visible:ring-offset-2 dark:text-brand-300 dark:hover:text-brand-200"
            >
              Use a legacy account
            </Link>
          </div>
        </section>
      </div>
    </div>
  </main>
);

export const LegacyLoginPage: React.FC = () => {
  const { login, loginWithCredentials, checkHealth, backendOnline } = useAuthStore();
  const org = useOrgStore((s) => s.settings);
  const navigate = useNavigate();

  const [phone, setPhone] = useState("01711-000001");
  const [password, setPassword] = useState("password123");
  const [isLoading, setIsLoading] = useState(false);
  const [isCheckingServer, setIsCheckingServer] = useState(true);

  useEffect(() => {
    checkHealth().finally(() => setIsCheckingServer(false));
  }, []);

  const handleManualSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsLoading(true);

    try {
      const result = await loginWithCredentials(phone, password);
      if (result.success) {
        toast.success("Authentication Successful", "Connected to live backend.");
        const user = useAuthStore.getState().user;
        if (["admin", "manager"].includes(user?.role ?? "")) navigate("/admin/dashboard");
        else if (user?.role === "staff") navigate("/staff/dashboard");
        else navigate("/customer/overview");
      } else {
        if (phone.includes("000002")) login("staff");
        else if (phone.includes("345678")) login("customer", "CUS-1024");
        else login("admin");

        toast.info("Demo Mode Active", "Logged in with standalone institutional data.");
        const user = useAuthStore.getState().user;
        if (["admin", "manager"].includes(user?.role ?? "")) navigate("/admin/dashboard");
        else if (user?.role === "staff") navigate("/staff/dashboard");
        else navigate("/customer/overview");
      }
    } catch {
      if (phone.includes("000002")) login("staff");
      else if (phone.includes("345678")) login("customer", "CUS-1024");
      else login("admin");

      toast.info("Demo Mode Active", "Logged in with standalone institutional data.");
      const user = useAuthStore.getState().user;
      if (["admin", "manager"].includes(user?.role ?? "")) navigate("/admin/dashboard");
      else if (user?.role === "staff") navigate("/staff/dashboard");
      else navigate("/customer/overview");
    } finally {
      setIsLoading(false);
    }
  };

  const handleQuickDemoLogin = async (role: "admin" | "staff" | "customer", customerId?: string) => {
    setIsLoading(true);

    const personaPhones: Record<string, string> = {
      admin: "01711-000001",
      staff: "01711-000002",
      customer: "01712-345678",
    };

    const phone = personaPhones[role];
    try {
      const result = await loginWithCredentials(phone, "password123");
      if (!result.success) {
        login(role, customerId);
      }
    } catch {
      login(role, customerId);
    } finally {
      setIsLoading(false);
    }

    if (["admin", "manager"].includes(role)) navigate("/admin/dashboard");
    else if (role === "staff") navigate("/staff/dashboard");
    else navigate("/customer/overview");
  };

  return (
    <div className="flex min-h-screen w-full bg-slate-50 dark:bg-slate-950">
      {/* Left Branding Hero (hidden on small screens) */}
      <div className="hidden lg:flex lg:w-1/2 relative bg-linear-to-br from-brand-900 via-brand-800 to-slate-900 text-white p-12 flex-col justify-between overflow-hidden">
        {/* Abstract financial grid pattern overlay */}
        <div className="absolute inset-0 opacity-10 bg-[radial-gradient(#ffffff_1px,transparent_1px)] bg-size-[24px_24px] pointer-events-none" />

        <div className="relative z-10">
          <div className="flex items-center gap-3">
            <div className="flex h-11 w-11 items-center justify-center rounded-2xl bg-white text-brand-900 font-extrabold text-xl shadow-lg">
              {org.name.substring(0, 1)}
            </div>
            <div>
              <h1 className="text-xl font-bold tracking-tight">{org.name}</h1>
            </div>
          </div>
        </div>

        <div className="relative z-10 space-y-6 max-w-lg">
          <Badge className="bg-brand-700/80 text-brand-100 border-brand-500/30 text-xs px-3 py-1 font-semibold">
            Institutional Microfinance Platform
          </Badge>
          <h2 className="text-3xl font-extrabold tracking-tight leading-tight text-white">
            Welcome to Easy MFI
          </h2>
          <p className="text-sm text-brand-100/80 leading-relaxed">
            Professional micro-credit operations platform enabling combined loan installment and savings collection, real-time branch performance monitoring, and institutional audit reporting.
          </p>

          <div className="grid grid-cols-2 gap-4 pt-2">
            <div className="rounded-xl bg-white/10 backdrop-blur-xs p-3.5 border border-white/10">
              <div className="flex items-center gap-2 text-brand-300 text-xs font-semibold mb-1">
                <Landmark className="h-4 w-4" /> Dual-Account Allocation
              </div>
              <p className="text-[11px] text-brand-100/70">
                Single payment seamlessly credited to loan and savings balances.
              </p>
            </div>

            <div className="rounded-xl bg-white/10 backdrop-blur-xs p-3.5 border border-white/10">
              <div className="flex items-center gap-2 text-emerald-300 text-xs font-semibold mb-1">
                <PiggyBank className="h-4 w-4" /> Multi-Branch Audit
              </div>
              <p className="text-[11px] text-brand-100/70">
                Live collection statistics with daily reconciliation reports.
              </p>
            </div>
          </div>
        </div>

        <div className="relative z-10 flex items-center justify-between text-xs text-brand-200/60 border-t border-white/10 pt-6">
          <span>Reg No: {org.registrationNo}</span>
          <span>Digital Microfinance System v2.4</span>
        </div>
      </div>

      {/* Right Login Panel */}
      <div className="flex-1 flex items-center justify-center p-6 sm:p-10">
        <motion.div
          initial={{ opacity: 0, y: 12 }}
          animate={{ opacity: 1, y: 0 }}
          className="w-full max-w-md space-y-5"
        >
          {/* Server Connection Status Banner */}
          <div className="flex items-center justify-between px-3.5 py-2 rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 text-xs">
            <div className="flex items-center gap-2">
              <Server className="h-3.5 w-3.5 text-slate-400" />
              <span className="text-slate-600 dark:text-slate-400 font-medium">Backend Engine:</span>
            </div>
            {isCheckingServer ? (
              <span className="text-slate-400">Detecting...</span>
            ) : backendOnline ? (
              <span className="flex items-center gap-1.5 text-emerald-600 dark:text-emerald-400 font-semibold text-[11px]">
                <span className="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
                Live MySQL Connected (:8000)
              </span>
            ) : (
              <span className="flex items-center gap-1.5 text-amber-600 dark:text-amber-400 font-semibold text-[11px]">
                <span className="h-2 w-2 rounded-full bg-amber-500" />
                Demo Fallback Active
              </span>
            )}
          </div>

          <div className="text-center lg:text-left">
            <div className="lg:hidden flex items-center justify-center gap-2 mb-4">
              <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-brand-700 text-white font-bold text-lg">
                {org.name.substring(0, 1)}
              </div>
              <span className="font-bold text-lg text-slate-900 dark:text-white">
                {org.name}
              </span>
            </div>
            <h2 className="text-2xl font-bold tracking-tight text-slate-900 dark:text-white">
              Portal Sign In
            </h2>
            <p className="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">
              Enter credentials or select a one-click persona below
            </p>
          </div>

          {/* Quick 1-Click Demo Launcher */}
          <div className="rounded-2xl border border-brand-200 bg-brand-50/60 p-4 dark:border-brand-900/50 dark:bg-brand-950/30 space-y-2.5">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold text-brand-900 dark:text-brand-200 flex items-center gap-1.5">
                <Sparkles className="h-3.5 w-3.5 text-brand-600" />
                Quick 1-Click Access
              </span>
              <Badge variant="default" className="text-[10px]">Instant Login</Badge>
            </div>
            <p className="text-[11px] text-slate-600 dark:text-slate-400">
              Select a persona to test role permissions and workflows:
            </p>

            <div className="grid grid-cols-3 gap-2 pt-1">
              <Button
                variant="default"
                size="sm"
                className="text-xs bg-brand-800 hover:bg-brand-900 text-white cursor-pointer"
                onClick={() => handleQuickDemoLogin("admin")}
                isLoading={isLoading}
              >
                Admin Portal
              </Button>
              <Button
                variant="primary"
                size="sm"
                className="text-xs bg-brand-600 hover:bg-brand-700 text-white cursor-pointer"
                onClick={() => handleQuickDemoLogin("staff")}
                isLoading={isLoading}
              >
                Staff Portal
              </Button>
              <Button
                variant="outline"
                size="sm"
                className="text-xs cursor-pointer"
                onClick={() => handleQuickDemoLogin("customer", "CUS-1024")}
                isLoading={isLoading}
              >
                Customer
              </Button>
            </div>
          </div>

          {/* Manual Login Form */}
          <form onSubmit={handleManualSubmit} className="space-y-4 pt-1">
            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                Mobile Number / Phone
              </label>
              <Input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                leftIcon={<Phone className="h-4 w-4" />}
                placeholder="017XXXXXXXX"
                required
              />
            </div>

            <div className="space-y-1.5">
              <div className="flex items-center justify-between">
                <label className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                  Password
                </label>
                <span className="text-xs text-brand-700 font-medium">Default: password123</span>
              </div>
              <Input
                type="password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                leftIcon={<Lock className="h-4 w-4" />}
                placeholder="••••••••"
                required
              />
            </div>

            <Button
              type="submit"
              variant="default"
              className="w-full h-11 text-sm font-semibold cursor-pointer"
              isLoading={isLoading}
            >
              Sign In to System <ArrowRight className="ml-2 h-4 w-4" />
            </Button>
          </form>

          <div className="text-center pt-3 border-t border-slate-200 dark:border-slate-800 text-[11px] text-slate-400 flex items-center justify-center gap-1.5">
            <ShieldCheck className="h-3.5 w-3.5 text-brand-600" />
            <span>256-bit SSL Encrypted • Financial Operations Grade</span>
          </div>
        </motion.div>
      </div>
    </div>
  );
};

export const LoginPage: React.FC = () => {
  if (!import.meta.env.VITE_CLERK_PUBLISHABLE_KEY) {
    return <LegacyLoginPage />;
  }

  return (
    <ClerkAuthLayout>
      <SignIn routing="hash" signUpUrl="/sign-up" />
    </ClerkAuthLayout>
  );
};

export const SignUpPage: React.FC = () => (
  <ClerkAuthLayout>
    <SignUp routing="hash" signInUrl="/login" />
  </ClerkAuthLayout>
);
