package com.carubra.pos;

import android.os.Bundle;

import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        // Daftarin plugin lokal (printer thermal BT/USB) sebelum bridge dibuat.
        registerPlugin(ThermalPrinterPlugin.class);
        registerPlugin(SecureCredentialPlugin.class);
        registerPlugin(CheckoutClockPlugin.class);
        super.onCreate(savedInstanceState);
    }
}
