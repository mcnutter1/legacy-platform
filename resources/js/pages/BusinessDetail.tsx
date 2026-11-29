import { useParams } from 'react-router';
import { EntityView } from './EntityDetail';

export default function BusinessDetail() {
  const { id = '' } = useParams();
  return <EntityView id={id} business />;
}
