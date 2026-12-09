package com.carubra.pos;

import android.os.SystemClock;
import android.provider.Settings;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

/** Monotonic lease clock scoped to one Android boot, immune to wall-clock edits. */
@CapacitorPlugin(name = "CheckoutClock")
public class CheckoutClockPlugin extends Plugin {
    @PluginMethod
    public void read(PluginCall call) {
        try {
            int bootCount = Settings.Global.getInt(getContext().getContentResolver(), Settings.Global.BOOT_COUNT);
            JSObject result = new JSObject();
            result.put("elapsedMs", SystemClock.elapsedRealtime());
            result.put("bootCount", bootCount);
            call.resolve(result);
        } catch (Exception e) {
            call.reject("Monotonic checkout clock unavailable", "clock_unavailable", e);
        }
    }
}
