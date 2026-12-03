import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_dotenv/flutter_dotenv.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:cambialo_app/core/api_client.dart';
import 'package:cambialo_app/screens/editar_perfil_screen.dart';
import 'package:cambialo_app/screens/propuesta_intercambio_screen.dart';
import 'package:cambialo_app/screens/negociacion_detalle_screen.dart';
import 'package:cambialo_app/screens/checkout_screen.dart';
import 'package:cambialo_app/screens/transporte_screen.dart';

void main() {
  setUpAll(() async {
    TestWidgetsFlutterBinding.ensureInitialized();
    dotenv.loadFromString(envString: 'API_URL=http://127.0.0.1:8000/api');
    SharedPreferences.setMockInitialValues({'auth_token': 'test-token'});
    await ApiClient.saveToken('test-token');
  });
  testWidgets('EditarPerfilScreen UI rendering test', (WidgetTester tester) async {
    final mockUser = {
      'nombres': 'John',
      'apellidos': 'Doe',
      'telefono': '8095551234',
      'nombre_usuario': 'johndoe',
      'profile_photo_url': 'https://i.ibb.co/avatar.png',
    };

    await tester.pumpWidget(MaterialApp(
      home: EditarPerfilScreen(user: mockUser),
    ));

    // Verify fields are populated
    expect(find.text('John'), findsOneWidget);
    expect(find.text('Doe'), findsOneWidget);
    expect(find.text('8095551234'), findsOneWidget);
    expect(find.text('johndoe'), findsOneWidget);

    // Verify Save button exists
    expect(find.text('Guardar cambios'), findsOneWidget);
  });

  testWidgets('PropuestaIntercambioScreen UI rendering test', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(
      home: PropuestaIntercambioScreen(
        receptorItemId: 123,
        nombreArticulo: 'Cámara Canon EOS',
        idCategoriaItem: 15, // Producto
      ),
    ));

    // Check loading indicator shows up initially
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
  });

  testWidgets('NegociacionDetalleScreen UI rendering test', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(
      home: NegociacionDetalleScreen(
        negociacionId: 456,
      ),
    ));

    // Check loading indicator shows up initially
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
  });

  testWidgets('CheckoutScreen shows dynamic ITBIS and DGII E31/E32 selector', (WidgetTester tester) async {
    final mockCarrito = {
      'tipo': 'producto',
      'datos_fiscales': {
        'tipo_comprobante': 'E32',
        'rnc_cliente': '',
        'razon_social': '',
      },
      'items_intencion_compra': [
        {
          'es_seleccionado': true,
          'cantidad': 2,
          'descuento': 50,
          'item': {
            'item': 'Laptop Test',
            'valor': 1000,
            'id_categoria_item': 1,
            'categoria': {'aplica_impuesto': true},
          },
        }
      ],
    };

    await tester.pumpWidget(MaterialApp(
      home: CheckoutScreen(carrito: mockCarrito),
    ));
    await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 200)));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 200));

    expect(find.text('Comprobante Fiscal (DGII)'), findsOneWidget);
    expect(find.text('Consumidor Final (E32)'), findsOneWidget);
    expect(find.text('Crédito Fiscal (E31)'), findsOneWidget);
    expect(find.text('ITBIS (18%)'), findsOneWidget);
    expect(find.text('RD\$ 342.00'), findsOneWidget);

    await tester.ensureVisible(find.text('Crédito Fiscal (E31)'));
    await tester.tap(find.text('Crédito Fiscal (E31)'));
    await tester.pump();
    expect(find.text('RNC o Cédula (9 u 11 dígitos) *'), findsOneWidget);
    expect(find.text('Razón Social / Nombre *'), findsOneWidget);
  });

  testWidgets('TransporteScreen renders Subtotal, ITBIS (18%) and Total Estimado', (WidgetTester tester) async {
    await tester.pumpWidget(const MaterialApp(
      home: TransporteScreen(),
    ));
    await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 200)));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 200));

    expect(find.text('Subtotal Estimado:', skipOffstage: false), findsOneWidget);
    expect(find.text('ITBIS (18%):', skipOffstage: false), findsOneWidget);
    expect(find.text('Total Estimado (incl. ITBIS):', skipOffstage: false), findsOneWidget);
  });

  testWidgets('CheckoutScreen does not apply ISR on category 29 services', (WidgetTester tester) async {
    final mockServicioCarrito = {
      'tipo': 'servicio',
      'datos_fiscales': {'tipo_comprobante': 'E32'},
      'items_intencion_compra': [
        {
          'es_seleccionado': true,
          'cantidad': 1,
          'descuento': 0,
          'item': {
            'item': 'Diseño Gráfico',
            'valor': 1000,
            'id_categoria_item': 29,
            'categoria': {'aplica_impuesto': true},
          },
        }
      ],
    };

    await tester.pumpWidget(MaterialApp(
      home: CheckoutScreen(carrito: mockServicioCarrito),
    ));
    await tester.runAsync(() => Future.delayed(const Duration(milliseconds: 200)));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 200));

    expect(find.textContaining('ISR'), findsNothing);
    expect(find.textContaining('ITBIS'), findsNothing);
    expect(find.text('RD\$ 1000.00'), findsWidgets);
  });
}
