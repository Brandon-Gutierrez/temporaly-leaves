/// Hora tal como la informa Comteco, para mostrarla tal cual.
///
/// El servidor entrega las horas con la zona de Comteco («2026-12-02T09:20:31-04:00»).
/// Aquí se toma el reloj de esa fecha («09:20:31») sin convertirla a la zona del
/// equipo: así una computadora con otra zona horaria o con la hora mal puesta
/// no cambia lo que se ve. El resultado es una fecha en UTC que solo sirve para
/// leer sus componentes (hora, minuto, segundo); no es un instante real.
DateTime? parseComtecoTime(Object? raw) {
  final match = RegExp(r'^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})')
      .firstMatch(raw?.toString().trim() ?? '');
  if (match == null) return null;
  int part(int group) => int.parse(match.group(group)!);
  return DateTime.utc(part(1), part(2), part(3), part(4), part(5), part(6));
}
